<?php

namespace App\Tests;

use App\Twig\RichTextExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Filtre rich_text (annonces, offres Focus emploi, carrousels, récaps) : la
 * mise en forme inconnue est retirée sans perdre le texte, le code actif est
 * supprimé. Sans base de données.
 */
final class RichTextTest extends KernelTestCase
{
    #[DataProvider('pastedContent')]
    public function testPastedTextIsKept(string $html, string $expected): void
    {
        self::assertSame($expected, $this->render($html));
    }

    /** @return iterable<string, array{string, string}> */
    public static function pastedContent(): iterable
    {
        yield 'texte en couleur' => ['<p><span style="color: rgb(0, 0, 0);">Poste à pourvoir</span></p>', '<p>Poste à pourvoir</p>'];
        yield 'gras dans un span' => ['<p><span style="color: red;"><strong>Profil</strong> recherché</span></p>', '<p><strong>Profil</strong> recherché</p>'];
        yield 'liste de l\'éditeur' => ['<ol><li data-list="bullet"><span class="ql-ui" contenteditable="false"></span><span style="color: red;">Mission</span></li></ol>', '<ol><li>Mission</li></ol>'];
        yield 'bloc et titre' => ['<div><h1>Titre</h1><p>Texte</p></div>', 'Titre<p>Texte</p>'];
    }

    public function testActiveContentIsStillRemoved(): void
    {
        $html = $this->render('<p><span onclick="alert(1)">Texte<script>alert(2)</script></span><a href="javascript:alert(3)">lien</a></p><style>p{}</style><iframe src="https://exemple.bj"></iframe>');

        self::assertStringContainsString('Texte', $html);
        foreach (['alert', 'onclick', '<script', '<style', 'p{}', '<iframe', 'javascript:'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $html);
        }
    }

    private function render(string $html): string
    {
        return static::getContainer()->get('twig')->getExtension(RichTextExtension::class)->richText($html);
    }
}
