<?php

namespace App\Tests;

use App\Contact\SpamDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpamDetectorTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string, string, bool, bool}> nom, téléphone, e-mail, message, doublon, spam attendu */
    public static function messages(): iterable
    {
        yield 'demande de renseignement' => [
            'Koffi Adjovi', '+22997123456', 'koffi.adjovi@gmail.com',
            'Bonjour, je souhaite savoir comment publier une annonce de décès dans votre journal. Merci d’avance.',
            false, false,
        ];
        yield 'partenariat avec un lien de site' => [
            'Aïcha Dossou-Yovo', '+22996543210', 'aicha@agence-lumiere.bj',
            'Nous sommes une agence de communication et souhaitons devenir partenaires. Notre site : https://agence-lumiere.bj',
            false, false,
        ];
        yield 'nom composé avec majuscule' => [
            'Jean-Claude Houngbo', '+22995001122', null,
            'Félicitations pour votre travail sur le dossier de la rentrée scolaire, je voulais le dire.',
            false, false,
        ];
        yield 'casino + liens' => [
            'Mike', '+79991234567', 'mike@mailinator.com',
            'Best CASINO bonus, play now http://win-big.xyz and http://poker-king.top click here',
            false, true,
        ];
        yield 'cyrillique avec lien' => [
            'Иван', '+79161234567', null,
            'Заработок в интернете без вложений, подробности на www.zarabotok.ru',
            false, true,
        ];
        yield 'seo + crypto' => [
            'Linda Marketing', '+22990000000', 'linda@seo-boost.com',
            'Nous pouvons augmenter votre trafic et vos backlinks, investissez aussi dans le bitcoin.',
            false, true,
        ];
        yield 'doublon seul sans autre signal' => [
            'Koffi Adjovi', '+22997123456', null,
            'Bonjour, pouvez-vous me rappeler au sujet de ma demande ?',
            true, false,
        ];
    }

    #[DataProvider('messages')]
    public function testClassification(string $name, string $phone, ?string $email, string $message, bool $duplicate, bool $expectedSpam): void
    {
        $detector = new SpamDetector();
        $result = $detector->analyse($name, $phone, $email, $message, $duplicate);

        self::assertSame($expectedSpam, $detector->isSpam($result['score']), \sprintf('score %d : %s', $result['score'], implode(' | ', $result['reasons'])));
        self::assertSame($expectedSpam || $result['score'] > 0, [] !== $result['reasons']);
    }

    public function testRandomNameAndFakePhoneAreSuspectButNotSpam(): void
    {
        $detector = new SpamDetector();
        $result = $detector->analyse('xKjHsdQwPl', '+22900000000', null, 'Bonjour, je voudrais des informations sur vos offres.');

        self::assertGreaterThanOrEqual(SpamDetector::SUSPECT_THRESHOLD, $result['score']);
        self::assertFalse($detector->isSpam($result['score']));
    }

    public function testScoreIsCappedAt100(): void
    {
        $result = (new SpamDetector())->analyse('http://x.ru', '+22900000000', 'a@yopmail.com', 'casino viagra bitcoin forex http://a.com http://b.com Заработок', true);

        self::assertSame(100, $result['score']);
    }
}
