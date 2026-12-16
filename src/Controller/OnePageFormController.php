<?php

namespace App\Controller;

use App\Contact\SpamDetector;
use App\Entity\Enum\ContactStatus;
use App\Entity\Enum\FormFieldType;
use App\Entity\OnePage;
use App\Entity\OnePageSubmission;
use App\Repository\OnePageRepository;
use App\Repository\OnePageSubmissionRepository;
use App\Service\OnePageFormValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reçoit le formulaire de n'importe quelle one-page, d'après les champs
 * déclarés dans l'admin. Les réponses se lisent dans « Réponses aux formulaires ».
 *
 * Pas de jeton CSRF : la page est du HTML enregistré en base, sans Twig, et
 * l'envoi n'utilise aucune session. Les envois en série sont freinés par
 * App\EventSubscriber\PublicPostThrottleSubscriber.
 */
final class OnePageFormController extends AbstractController
{
    #[Route('/{slug}/formulaire', name: 'app_onepage_form', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['POST'], priority: -100)]
    public function submit(
        string $slug,
        Request $request,
        OnePageRepository $onePageRepository,
        OnePageSubmissionRepository $submissionRepository,
        OnePageFormValidator $validator,
        SpamDetector $spamDetector,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $page = $onePageRepository->findOneBy(['slug' => $slug]);
        if (null === $page || [] === $page->getFormFields() || (!$page->isPublished() && !$this->isGranted('onepages.manage'))) {
            return $this->json(['error' => 'Ce formulaire n\'est plus ouvert.'], 404);
        }

        try {
            $input = $request->getPayload()->all();
        } catch (JsonException) {
            return $this->json(['error' => 'Envoi illisible.'], 400);
        }

        // Champ piège, invisible à l'écran : seul un robot le remplit.
        if ('' !== ($input[OnePage::HONEYPOT_FIELD] ?? '')) {
            return $this->json(['ok' => true]);
        }

        try {
            $answers = $validator->validate($page, $input);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }
        if ([] === $answers) {
            return $this->json(['error' => 'Le formulaire est vide.'], 422);
        }

        // Comme pour « Nous joindre », un envoi jugé spam est gardé, dans l'onglet « Spam ».
        $ofType = static fn (FormFieldType ...$types): array => array_values(array_intersect_key($answers, array_flip(array_column(
            array_filter($page->getFormFields(), static fn (array $field): bool => \in_array(FormFieldType::from($field['type']), $types, true)),
            'name',
        ))));
        $analysis = $spamDetector->analyse(
            '',
            $ofType(FormFieldType::Phone)[0] ?? '',
            $ofType(FormFieldType::Email)[0] ?? null,
            implode("\n", $ofType(FormFieldType::Text, FormFieldType::Textarea)),
            $submissionRepository->hasRecentDuplicate($page, $answers),
        );

        $submission = (new OnePageSubmission($page, $answers))->setSpamAnalysis($analysis['score'], $analysis['reasons']);
        if ($spamDetector->isSpam($analysis['score'])) {
            $submission->setStatus(ContactStatus::Spam);
        }
        $entityManager->persist($submission);
        $entityManager->flush();

        return $this->json(['ok' => true], 201);
    }
}
