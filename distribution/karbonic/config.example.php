<?php

declare(strict_types=1);

/**
 * Exemple de configuration du point d'accès de diffusion Karbonic.
 *
 * À COPIER HORS DE LA RACINE WEB (par exemple ../config-karbonic.php ou
 * /home/<compte>/karbonic-config.php), puis à désigner par la variable
 * d'environnement KGED_KARBONIC_CONFIG (recommandé sur Infomaniak) ou par le
 * fichier ../config-karbonic.php (parent de la racine web).
 *
 * Ne mettez JAMAIS ce fichier rempli dans le dépôt Git.
 */

return [
    // Dossier contenant `versions.json` et `archives/` (écrit par tools/publier-version.php).
    'donnees' => '/chemin/hors/racine-web/donnees',
    // Fichier JSONL de journalisation des vérifications et téléchargements, HORS racine web.
    'journal' => '/chemin/hors/racine-web/journal/diffusion.jsonl',
    // Hachage du mot de passe de la page admin.php (password_hash, PASSWORD_DEFAULT).
    'admin_mot_de_passe_hash' => '$2y$10$remplacez_par_un_vrai_hachage',
    // Clés d'accès : une par client, libellé => hachage password_hash de la clé.
    // Générer avec : php distribution/karbonic/nouvelle-cle.php <libellé>
    // Clé publique Ed25519 de diffusion (défaut : cle-publique.pub à côté du point d'accès) ; sert à refuser
    // de pousser une version non signée.
    // 'cle_publique' => '/chemin/hors/racine-web/cle-publique.pub',
    'cles' => [
        // 'waelti' => '$2y$10$...',
    ],
];
