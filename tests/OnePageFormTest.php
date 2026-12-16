<?php

namespace App\Tests;

use App\Entity\OnePage;
use App\Entity\OnePageSubmission;
use App\Repository\OnePageViewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Formulaire d'une one-page. Base de test (suffixe « _test »), voir CouncilMeetingTest pour la préparer. */
final class OnePageFormTest extends WebTestCase
{
    public function testAnswersFollowTheDeclaredFields(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $em->getConnection()->getDatabase(), 'Les tests ne vident qu’une base de test.');
        // Dans cet ordre : OnePageTest coupe les clés étrangères, donc la suppression en cascade.
        foreach (['one_page_submission', 'one_page_view', 'one_page'] as $table) {
            $em->getConnection()->executeStatement('DELETE FROM '.$table);
        }
        static::getContainer()->get('cache.rate_limiter')->clear();

        $em->persist((new OnePage())->setTitle('Salon')->setSlug('salon')->setHtml('<p>Salon</p>')->setPublished(true)->setFormFields([
            ['name' => 'entreprise', 'label' => 'Entreprise', 'type' => 'text', 'required' => true, 'maxLength' => 20],
            ['name' => 'telephone', 'label' => 'Téléphone', 'type' => 'tel', 'required' => true],
            ['name' => 'jours', 'label' => 'Jours', 'type' => 'choices', 'options' => ['Samedi', 'Dimanche']],
        ]));
        $em->flush();

        $valid = ['entreprise' => 'Les Saveurs', 'telephone' => '01 97 45 12 36', 'jours' => ['Samedi', 'Dimanche'], 'intrus' => 'x'];
        foreach ([['entreprise' => ' '], ['entreprise' => str_repeat('a', 21)], ['telephone' => '123'], ['jours' => ['Lundi']]] as $wrong) {
            $client->request('POST', '/i/salon/formulaire', $wrong + $valid);
            self::assertResponseStatusCodeSame(422);
        }
        $client->request('POST', '/i/salon/formulaire', ['site' => 'robot'] + $valid);
        self::assertResponseStatusCodeSame(200);
        $client->request('POST', '/i/salon/formulaire', $valid);
        self::assertResponseStatusCodeSame(201);

        $submissions = static::getContainer()->get(EntityManagerInterface::class)->getRepository(OnePageSubmission::class)->findAll();
        self::assertCount(1, $submissions);
        self::assertEquals(['entreprise' => 'Les Saveurs', 'telephone' => '+2290197451236', 'jours' => 'Samedi, Dimanche'], $submissions[0]->getAnswers());

        $client->request('GET', '/i/salon');
        self::assertStringContainsString('/i/salon/vue', (string) $client->getResponse()->getContent());
        foreach (['Mozilla/5.0', 'Mozilla/5.0', 'Googlebot/2.1'] as $agent) {
            $client->request('POST', '/i/salon/vue', ['source' => 'WhatsApp', 'visitorId' => 'abc'], server: ['HTTP_USER_AGENT' => $agent]);
            self::assertResponseStatusCodeSame(204);
        }
        $stats = static::getContainer()->get(OnePageViewRepository::class)->statsByPage(null);
        $row = reset($stats);
        self::assertSame([2, 1, 1, ['whatsapp' => 2]], [$row['views'], $row['visitors'], $row['responses'], $row['sources']]);
    }
}
