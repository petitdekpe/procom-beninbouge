# Bénin Bouge (PWA iPhone)

Application web installable qui reprend les écrans de l'application Android
« Bénin Bouge » (articles et circuit de relecture, récaps, carrousels, documents, régie,
profil, à traiter) au-dessus de l'API `/api/mobile/v1`.

- Adresse : `https://<site>/redaction/index.html`
- Installation sur iPhone : Safari → Partager → « Sur l'écran d'accueil ».
- Aucun build : fichiers statiques (modules ES, sans dépendance à installer).
  Déployer = copier ce dossier dans `public/`. Rien à migrer, aucun cache à vider.
- À chaque modification d'un fichier du dossier, augmenter `VERSION` dans `sw.js`
  (et garder la liste `SHELL` à jour si un fichier est ajouté ou retiré), sinon
  les téléphones gardent l'ancienne version.
- Hors ligne : l'interface se charge depuis le cache, les articles sont écrits
  en brouillon local (IndexedDB) et envoyés au retour du réseau.
- Limite connue : pas de notification push (le site n'a pas de serveur Web Push).
  La pastille « à traiter » se met à jour quand l'application est ouverte.
