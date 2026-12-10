<?php

namespace App\Contact;

use Symfony\Component\String\UnicodeString;

/**
 * Note la probabilité qu'un message du formulaire « Nous joindre » soit du
 * spam, sans service externe : une somme de signaux simples (liens, mots
 * typiques, alphabet inattendu, adresse jetable, nom ou numéro bidon,
 * message déjà reçu). Chaque signal ajoute des points et une raison lisible
 * affichée dans l'administration ; à partir de SPAM_THRESHOLD le message est
 * classé « Spam » (il reste consultable, jamais supprimé automatiquement).
 */
final class SpamDetector
{
    public const SPAM_THRESHOLD = 50;

    public const SUSPECT_THRESHOLD = 25;

    /** Mots et expressions (sans accents, en minuscules) fréquents dans le spam. */
    private const KEYWORDS = [
        'casino', 'poker', 'viagra', 'cialis', 'bitcoin', 'crypto', 'forex', 'binance',
        'backlink', 'buy followers', 'acheter des followers', 'porn', 'xxx', 'escort',
        'click here', 'cliquez ici', 'make money', 'work from home', 'earn money',
        'gagner de l argent facilement', 'pret rapide', 'investissement garanti',
        'referencement naturel', 'premiere page de google', 'augmenter votre trafic',
        'dating', 'rencontre sexy', 'weight loss', 'perte de poids', 'you have won', 'vous avez gagne',
    ];

    private const DISPOSABLE_DOMAINS = [
        'mailinator.com', 'yopmail.com', 'yopmail.fr', 'guerrillamail.com', 'sharklasers.com',
        'tempmail.com', 'temp-mail.org', '10minutemail.com', 'trashmail.com', 'getnada.com',
        'throwawaymail.com', 'maildrop.cc', 'dispostable.com', 'fakeinbox.com',
    ];

    /**
     * @return array{score: int, reasons: list<string>}
     */
    public function analyse(string $fullName, string $phone, ?string $email, string $message, bool $duplicate = false): array
    {
        $score = 0;
        $reasons = [];
        $add = static function (int $points, string $reason) use (&$score, &$reasons): void {
            $score += $points;
            $reasons[] = $reason;
        };

        $linkCount = $this->countLinks($message);
        if ($linkCount >= 2) {
            $add(45, \sprintf('%d liens dans le message', $linkCount));
        } elseif (1 === $linkCount) {
            $add(25, 'Un lien dans le message');
        }
        if ($this->countLinks($fullName) > 0) {
            $add(40, 'Adresse web dans le nom');
        }

        $haystack = $this->normalize($message.' '.$fullName);
        $hits = array_values(array_filter(self::KEYWORDS, static fn (string $word) => str_contains($haystack, $word)));
        if ([] !== $hits) {
            $add(min(50, 25 * \count($hits)), 'Vocabulaire typique du spam : '.implode(', ', \array_slice($hits, 0, 3)));
        }

        if (1 === preg_match('/[\p{Cyrillic}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]/u', $message.' '.$fullName)) {
            $add(40, 'Alphabet inhabituel pour le site (cyrillique, asiatique…)');
        }

        if (null !== $email && '' !== $email) {
            $domain = strtolower((string) substr((string) strrchr($email, '@'), 1));
            if (\in_array($domain, self::DISPOSABLE_DOMAINS, true)) {
                $add(30, 'Adresse e-mail jetable');
            }
        }

        if ($this->looksRandom($fullName)) {
            $add(25, 'Nom qui ressemble à du texte aléatoire');
        } elseif (1 === preg_match('/\d{3,}/', $fullName)) {
            $add(15, 'Chiffres dans le nom');
        }

        $localDigits = preg_replace('/^\+\d{1,4}/', '', $phone) ?? $phone;
        if (\strlen($localDigits) >= 8 && (\count(array_unique(str_split($localDigits))) <= 2 || str_contains('01234567890123456789', $localDigits) || str_contains('98765432109876543210', $localDigits))) {
            $add(20, 'Numéro de téléphone peu plausible');
        }

        if (1 === preg_match('/(.)\1{7,}/u', $message)) {
            $add(15, 'Caractères répétés à la suite');
        }

        $letters = preg_replace('/[^\p{L}]/u', '', $message) ?? '';
        if (mb_strlen($letters) >= 25 && mb_strlen(preg_replace('/[^\p{Lu}]/u', '', $letters) ?? '') / mb_strlen($letters) > 0.7) {
            $add(15, 'Message presque entièrement en majuscules');
        }

        if ($duplicate) {
            $add(40, 'Même message déjà reçu récemment');
        }

        return ['score' => min(100, $score), 'reasons' => $reasons];
    }

    public function isSpam(int $score): bool
    {
        return $score >= self::SPAM_THRESHOLD;
    }

    /** Nombre d'adresses web : http(s)://, www. ou nom de domaine suivi d'un chemin ou d'une extension courante. */
    private function countLinks(string $text): int
    {
        return preg_match_all('~(?:https?://|www\.)\S+|\b[a-z0-9-]+\.(?:com|net|org|info|biz|xyz|top|ru|cn|click|online|site|shop|club)\b~i', $text);
    }

    private function normalize(string $text): string
    {
        // Les apostrophes typographiques deviennent des espaces, comme dans la liste de mots.
        return (new UnicodeString(str_replace(['’', '\'', '-'], ' ', $text)))->ascii()->lower()->toString();
    }

    /** Suite de lettres sans voyelle, ou mélange de majuscules et minuscules sans logique (« xKjHsdQw »). */
    private function looksRandom(string $name): bool
    {
        foreach (preg_split('/[\s\-\']+/u', trim($name)) ?: [] as $word) {
            $length = mb_strlen($word);
            if ($length < 6 || 1 !== preg_match('/^\p{L}+$/u', $word)) {
                continue;
            }
            if (1 !== preg_match('/[aeiouyàâäéèêëîïôöùûü]/iu', $word)) {
                return true;
            }
            // Majuscules en plein mot : « JeanClaude » en a 1, un texte aléatoire en a plusieurs.
            if (preg_match_all('/(?<=\p{Ll})\p{Lu}/u', $word) >= 2) {
                return true;
            }
        }

        return false;
    }
}
