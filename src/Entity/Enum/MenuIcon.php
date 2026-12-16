<?php

namespace App\Entity\Enum;

/**
 * Icônes proposées pour le menu du site (App\Entity\MenuItem). Tracées à la
 * couleur du texte : elles suivent le thème clair ou sombre, contrairement à
 * une image envoyée.
 */
enum MenuIcon: string
{
    case Home = 'home';
    case Pin = 'pin';
    case News = 'news';
    case Play = 'play';
    case Phone = 'phone';
    case Images = 'images';
    case Folder = 'folder';
    case File = 'file';
    case Megaphone = 'megaphone';
    case Briefcase = 'briefcase';
    case Landmark = 'landmark';
    case Calendar = 'calendar';
    case Users = 'users';
    case Mail = 'mail';
    case Star = 'star';
    case Info = 'info';

    public function label(): string
    {
        return match ($this) {
            self::Home => 'Maison',
            self::Pin => 'Repère de carte',
            self::News => 'Journal',
            self::Play => 'Lecture vidéo',
            self::Phone => 'Téléphone (vidéo verticale)',
            self::Images => 'Images',
            self::Folder => 'Dossier',
            self::File => 'Document',
            self::Megaphone => 'Mégaphone',
            self::Briefcase => 'Mallette (emploi)',
            self::Landmark => 'Institution',
            self::Calendar => 'Calendrier',
            self::Users => 'Personnes',
            self::Mail => 'Enveloppe',
            self::Star => 'Étoile',
            self::Info => 'Information',
        };
    }

    /** Contenu d'un <svg viewBox="0 0 24 24"> dessiné au trait. */
    public function svg(): string
    {
        return match ($this) {
            self::Home => '<path d="M3 11.5 12 4l9 7.5"/><path d="M5 10v9a1 1 0 0 0 1 1h4v-6h4v6h4a1 1 0 0 0 1-1v-9"/>',
            self::Pin => '<path d="M12 21s7-6.2 7-11.5a7 7 0 1 0-14 0C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/>',
            self::News => '<path d="M4 5h13v14H6a2 2 0 0 1-2-2V5Z"/><path d="M17 9h3v8a2 2 0 0 1-2 2"/><path d="M7.5 9h6M7.5 12.5h6M7.5 16h4"/>',
            self::Play => '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3Z"/>',
            self::Phone => '<rect x="7" y="2.5" width="10" height="19" rx="2.2"/><path d="m11 9.5 3 2.5-3 2.5Z"/>',
            self::Images => '<rect x="3" y="5" width="18" height="14" rx="1.5"/><circle cx="9" cy="11" r="2"/><path d="m3 17 4.5-4 3 2.5L17 11l4 4"/>',
            self::Folder => '<path d="M3 7a1 1 0 0 1 1-1h6l2 2h8a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V7Z"/>',
            self::File => '<path d="M7 3h7l5 5v11a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 16.5h6"/>',
            self::Megaphone => '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
            self::Briefcase => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M3 13h18"/>',
            self::Landmark => '<path d="m3 10 9-6 9 6"/><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8"/><path d="M3 20h18"/>',
            self::Calendar => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
            self::Users => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
            self::Mail => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6.5L2 7"/>',
            self::Star => '<path d="m12 3 2.7 5.8 6.3.8-4.6 4.4 1.2 6.3L12 17.2l-5.6 3.1 1.2-6.3L3 9.6l6.3-.8Z"/>',
            self::Info => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 7.8v.2"/>',
        };
    }
}
