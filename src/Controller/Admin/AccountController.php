<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Form\PasswordChangeType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Mon compte » : changement de son propre mot de passe. Ouvert à tout
 * compte connecté, quels que soient ses rôles : c'est aussi la page où
 * l'on arrive à la première connexion avec un mot de passe temporaire
 * (App\EventSubscriber\PasswordChangeSubscriber).
 */
#[IsGranted('IS_AUTHENTICATED')]
#[Route('/admin/compte')]
final class AccountController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $hasher,
        private Security $security,
    ) {
    }

    #[Route('/mot-de-passe', name: 'admin_account_password', methods: ['GET', 'POST'])]
    public function password(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(PasswordChangeType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newPassword = (string) $form->get('newPassword')->getData();

            if ($this->hasher->isPasswordValid($user, $newPassword)) {
                $form->get('newPassword')->get('first')->addError(new \Symfony\Component\Form\FormError('Choisissez un mot de passe différent de l\'actuel.'));
            } else {
                $wasTemporary = $user->isMustChangePassword();
                $user->setPassword($this->hasher->hashPassword($user, $newPassword));
                $user->setMustChangePassword(false);
                $this->entityManager->flush();

                // Changer de mot de passe coupe toutes les sessions ouvertes (celle-ci
                // comprise, voir User::isEqualTo()) : on se reconnecte avec le nouveau.
                $this->security->logout(false);
                $this->addFlash('success', $wasTemporary
                    ? 'Mot de passe enregistré, bienvenue ! Connectez-vous avec votre nouveau mot de passe.'
                    : 'Mot de passe modifié. Connectez-vous avec votre nouveau mot de passe.');

                return $this->redirectToRoute('admin_login');
            }
        }

        return $this->render('admin/account/password.html.twig', [
            'form' => $form,
            'temporary' => $user->isMustChangePassword(),
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
