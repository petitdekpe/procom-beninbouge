<?php

namespace App\Service;

use App\Entity\OnePage;
use Twig\Environment;

/**
 * Assemble le document HTML d'une one-page. Deux écritures sont acceptées
 * dans le champ HTML de l'admin :
 * - le contenu de la page seul : le <head> (titre, description, aperçu de
 *   partage, favicon, CSS) est fourni par templates/onepage/show.html.twig ;
 * - un document complet, avec son propre <head> : il est gardé tel quel, le
 *   CSS du champ CSS étant seulement ajouté à la fin de son <head>.
 * Une page publiée reçoit aussi le script qui compte ses vues.
 */
final class OnePageRenderer
{
    /**
     * Le site navigue avec Turbo, qui remplace le contenu sans recharger la
     * page : les styles du site s'appliqueraient à la one-page, et les scripts
     * de celle-ci resteraient actifs ensuite. Cette balise impose un vrai chargement.
     */
    public const FULL_LOAD_META = '<meta name="turbo-visit-control" content="reload">';

    public function __construct(
        private Environment $twig,
    ) {
    }

    public function render(OnePage $page): string
    {
        $html = (string) $page->getHtml();
        // Un « </style » dans le CSS (commentaire, content:) fermerait la balise trop tôt.
        $css = str_ireplace('</style', '<\/style', (string) $page->getCss());

        $headEnd = stripos($html, '</head>');
        if (false !== stripos($html, '<html') && false !== $headEnd) {
            $style = '' !== trim($css) ? "<style>\n".$css."\n</style>\n" : '';

            // Un brouillon n'est pas compté : seule l'équipe le voit.
            $tracker = $page->isPublished() ? $this->twig->render('onepage/_tracker.html.twig', ['page' => $page]) : '';

            return substr_replace($html, self::FULL_LOAD_META."\n".$style.$tracker, $headEnd, 0);
        }

        return $this->twig->render('onepage/show.html.twig', [
            'page' => $page,
            'css' => $css,
        ]);
    }
}
