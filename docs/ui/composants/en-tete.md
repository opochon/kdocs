# En-tête commun

Source : `templates/partiels/entete.twig`, inclus une seule fois par `layout.twig`.
Logo, recherche globale, Nouveau, notifications et compte ; aucune variable de build dans l'en-tête.
Structure alignée sur la maquette `Entete.dc.html` : aucun contrôle supplémentaire entre la recherche et Nouveau.
`ged.js` focalise la recherche sur Ctrl K / Cmd K, et le formulaire GET conserve `q`.
Nouveau ouvre un dropdown Bootstrap : Importer des fichiers (dépôt global existant), Nouveau dossier
(`/documents?creer=dossier`, ouvre le vrai formulaire), document depuis un modèle (`/modeles`, bientôt).
Les permissions de dépôt sont annoncées au rendu ; le serveur contrôle chaque écriture.
Notifications ouvre un offcanvas avec les accès aux pièces et étapes en attente ; aucun faux événement.
L'avatar représente le compte courant sans identité fictive en dur ; son menu ouvre les réglages et le thème.
Le build reste dans Application → État et version et dans le pied de diagnostic.
Oracle : `cadre-v5.spec.ts` (navigation, Ctrl K, menu).

Compatibilité : l'icône de dossier à côté d'Importer des fichiers importe un répertoire et garde son
arborescence (`depot-global-dossier`, filechooser historique). Nouveau dossier utilise le formulaire
réel de Documents (`cadre-nouveau-dossier`). Les vues enregistrées et leurs repères `menu-vue-*`
sont accessibles dans le menu du compte ; elles continuent à viser leurs identifiants réels.
