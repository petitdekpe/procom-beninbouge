<?php

namespace App\Controller\Admin;

use App\Entity\MenuItem;
use App\Form\MenuItemAdminType;
use App\Repository\MenuItemRepository;
use App\Service\ImageUploader;
use App\Service\MenuBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Menu principal du site : entrées, sous-menus, ordre, icônes et logos.
 */
#[IsGranted('settings.manage')]
#[Route('/admin/menu')]
final class MenuController extends AbstractController
{
    public function __construct(
        private MenuItemRepository $menuItemRepository,
        private MenuBuilder $menuBuilder,
        private EntityManagerInterface $entityManager,
        private ImageUploader $imageUploader,
    ) {
    }

    #[Route('', name: 'admin_menu_index', methods: ['GET'])]
    public function index(): Response
    {
        $rows = [];
        foreach ($this->levelRows(null) as $row) {
            array_push($rows, $row, ...$this->levelRows($row['item']));
        }

        return $this->render('admin/menu/index.html.twig', ['rows' => $rows]);
    }

    #[Route('/new', name: 'admin_menu_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        // « + Sous-menu » : l'emplacement est déjà choisi.
        $parent = $this->menuItemRepository->find($request->query->getInt('parent'));

        return $this->handleForm($request, (new MenuItem())->setParent(null === $parent?->getParent() ? $parent : null));
    }

    #[Route('/{id}/edit', name: 'admin_menu_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, MenuItem $item): Response
    {
        return $this->handleForm($request, $item);
    }

    #[Route('/{id}/toggle', name: 'admin_menu_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggle(Request $request, MenuItem $item): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $item->setEnabled(!$item->isEnabled());
            $this->entityManager->flush();

            $this->addFlash('success', $item->isEnabled() ? 'Entrée affichée.' : 'Entrée masquée.');
        }

        return $this->redirectToRoute('admin_menu_index');
    }

    #[Route('/{id}/move/{direction}', name: 'admin_menu_move', requirements: ['id' => '\d+', 'direction' => 'up|down'], methods: ['POST'])]
    public function move(Request $request, MenuItem $item, string $direction): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $level = $this->menuItemRepository->findLevel($item->getParent());
            $from = (int) array_search($item, $level, true);
            $to = max(0, min(\count($level) - 1, $from + ('up' === $direction ? -1 : 1)));
            [$level[$from], $level[$to]] = [$level[$to], $level[$from]];
            foreach ($level as $position => $sibling) {
                $sibling->setPosition($position);
            }
            $this->entityManager->flush();
        }

        return $this->redirectToRoute('admin_menu_index');
    }

    #[Route('/{id}/delete', name: 'admin_menu_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, MenuItem $item): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $files = [];
            foreach ([...$this->menuItemRepository->findLevel($item), $item] as $removed) {
                array_push($files, $removed->getImage(), $removed->getImageDark());
                $this->entityManager->remove($removed);
            }
            $this->entityManager->flush();
            array_map($this->imageUploader->remove(...), $files);

            $this->addFlash('success', 'Entrée supprimée du menu.');
        }

        return $this->redirectToRoute('admin_menu_index');
    }

    private function handleForm(Request $request, MenuItem $item): Response
    {
        $isNew = null === $item->getId();
        $oldParent = $item->getParent();
        $oldFiles = array_filter([$item->getImage(), $item->getImageDark()]);
        $heading = $isNew ? 'Ajouter une entrée au menu' : \sprintf('Modifier « %s »', $item->getLabel());

        $form = $this->createForm(MenuItemAdminType::class, $item, [
            'parents' => array_values(array_filter($this->menuItemRepository->findLevel(null), static fn (MenuItem $other): bool => $other !== $item)),
            'has_children' => !$isNew && [] !== $this->menuItemRepository->findLevel($item),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->storeImages($form, $item)) {
            // Nouvelle, ou déplacée vers un autre niveau : à la fin.
            if ($isNew || $item->getParent() !== $oldParent) {
                $level = $this->menuItemRepository->findLevel($item->getParent());
                $item->setPosition([] === $level ? 0 : end($level)->getPosition() + 1);
            }
            $this->entityManager->persist($item);
            $this->entityManager->flush();
            array_map($this->imageUploader->remove(...), array_diff($oldFiles, [$item->getImage(), $item->getImageDark()]));

            $this->addFlash('success', 'Menu mis à jour.');

            return $this->redirectToRoute('admin_menu_index');
        }

        return $this->render('admin/menu/form.html.twig', [
            'item' => $item,
            'form' => $form,
            'heading' => $heading,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function storeImages(FormInterface $form, MenuItem $item): bool
    {
        if ($form->has('removeImages') && $form->get('removeImages')->getData()) {
            $item->setImage(null)->setImageDark(null);
        }

        $light = $form->get('imageFile')->getData();
        $dark = $form->get('imageDarkFile')->getData();
        if ($dark instanceof UploadedFile && !$light instanceof UploadedFile && null === $item->getImage()) {
            $form->get('imageDarkFile')->addError(new FormError('Ajoutez aussi le logo principal : cette version ne fait que le remplacer sur fond sombre.'));

            return false;
        }

        $field = 'imageFile';
        try {
            if ($light instanceof UploadedFile) {
                $item->setImage($this->imageUploader->uploadLogo($light));
            }
            $field = 'imageDarkFile';
            if ($dark instanceof UploadedFile) {
                $item->setImageDark($this->imageUploader->uploadLogo($dark));
            }
        } catch (FileException $e) {
            $form->get($field)->addError(new FormError($e->getMessage()));

            return false;
        }

        return true;
    }

    /**
     * Les lignes du tableau pour le menu (null) ou le sous-menu de $parent.
     *
     * @return list<array{item: MenuItem, href: ?string, first: bool, last: bool}>
     */
    private function levelRows(?MenuItem $parent): array
    {
        $rows = [];
        $level = $this->menuItemRepository->findLevel($parent);
        foreach ($level as $i => $item) {
            $rows[] = [
                'item' => $item,
                'href' => $this->menuBuilder->href($item),
                'first' => 0 === $i,
                'last' => \count($level) - 1 === $i,
            ];
        }

        return $rows;
    }
}
