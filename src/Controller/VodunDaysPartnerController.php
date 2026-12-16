<?php

namespace App\Controller;

use App\Contact\CountryCallingCodes;
use App\Contact\SpamDetector;
use App\Entity\ContactMessage;
use App\Entity\Enum\ContactStatus;
use App\Entity\Enum\ContactSubject;
use App\Repository\ContactMessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Reçoit le formulaire de la one-page « Partenaires Vodun Days 2027 ». Chaque
 * inscription devient un message « Devenir partenaire » dans l'admin (page
 * « Messages »).
 *
 * Pas de jeton CSRF : la page est du HTML enregistré en base, sans Twig, et
 * l'envoi n'utilise aucune session. Les envois en série sont freinés par
 * App\EventSubscriber\PublicPostThrottleSubscriber.
 */
final class VodunDaysPartnerController extends AbstractController
{
    #[Route('/partenaires/vodun-days-2027', name: 'app_vodun_days_partner', methods: ['POST'])]
    public function register(
        Request $request,
        EntityManagerInterface $entityManager,
        ValidatorInterface $validator,
        ContactMessageRepository $contactMessageRepository,
        SpamDetector $spamDetector,
    ): JsonResponse {
        $field = static fn (string $name): string => trim($request->request->getString($name));

        // Champ piège, invisible à l'écran : seul un robot le remplit.
        if ('' !== $field('site')) {
            return $this->json(['ok' => true]);
        }

        $company = $field('entreprise');
        $activity = $field('activite');
        if ('' === $company || mb_strlen($company) > 150) {
            return $this->json(['error' => 'Indiquez le nom de votre entreprise (150 caractères au maximum).'], 422);
        }
        if ('' === $activity || mb_strlen($activity) > 250) {
            return $this->json(['error' => 'Décrivez votre activité en 250 caractères au maximum.'], 422);
        }

        $phone = $this->normalizePhone($field('telephone'));
        $whatsapp = $this->normalizePhone($field('whatsapp'));
        foreach ([$phone, $whatsapp] as $number) {
            // Au Bénin : 10 chiffres, ou 8 pour qui donne encore l'ancien format.
            if (str_starts_with($number, '+229') && !\in_array(\strlen($number), [12, 14], true)) {
                return $this->json(['error' => 'Vérifiez votre numéro : un numéro béninois compte 10 chiffres.'], 422);
            }
        }
        $message = (new ContactMessage())
            ->setFullName($field('representant'))
            ->setPhone($phone)
            ->setSubject(ContactSubject::Partnership)
            ->setMessage(implode("\n", [
                'Inscription Vodun Days 2027',
                'Entreprise : '.$company,
                'Activité : '.$activity,
                'WhatsApp : '.('' === $whatsapp || $whatsapp === $phone ? 'même numéro' : $whatsapp),
            ]));

        $violations = $validator->validate($message);
        if (\count($violations) > 0) {
            return $this->json(['error' => $violations[0]->getMessage()], 422);
        }

        // Comme pour « Nous joindre », un envoi jugé spam est gardé, dans l'onglet « Spam ».
        $analysis = $spamDetector->analyse(
            (string) $message->getFullName(),
            $phone,
            null,
            (string) $message->getMessage(),
            $contactMessageRepository->hasRecentDuplicate((string) $message->getMessage()),
        );
        $message->setSpamAnalysis($analysis['score'], $analysis['reasons']);
        if ($spamDetector->isSpam($analysis['score'])) {
            $message->setStatus(ContactStatus::Spam);
        }

        $entityManager->persist($message);
        $entityManager->flush();

        return $this->json(['ok' => true], 201);
    }

    /** Numéro saisi librement : « +229 01… », « 00229… » ou « 01… », sans indicatif (Bénin). */
    private function normalizePhone(string $input): string
    {
        $digits = (string) preg_replace('/\D+/', '', $input);

        return match (true) {
            '' === $digits => '',
            str_starts_with($input, '+') => '+'.$digits,
            str_starts_with($digits, '00') => '+'.substr($digits, 2),
            // « 229 01 00 00 00 00 » : l'indicatif, sans le « + ».
            13 === \strlen($digits) && str_starts_with($digits, '229') => '+'.$digits,
            default => CountryCallingCodes::DEFAULT.$digits,
        };
    }
}
