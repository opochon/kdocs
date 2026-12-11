# API - demandes de classification (parité SharePoint Syntex)

Deux routes permettent à un agent ou à un connecteur de **demander au fonds** de classer une pièce ou
un dossier. GEDv2 répond avec **sa proposition réelle**, calculée par la source unique
`Ged\Classement\PropositionDocument` : aucun service Microsoft n'est appelé, aucune valeur n'est
inventée. Ce sont des lectures : le jeton `documents_lecture` suffit, rien n'est écrit.

Même porte que `/api/v1/documents` : `Authorization: Bearer <jeton>` ; le jeton est lié à un compte et
les droits de ce compte s'appliquent (une pièce ou un dossier hors de ses dossiers n'est jamais
révélé).

## POST /api/v1/classification/fichier

Corps JSON (ou formulaire) : `{"document": 12}` **ou** `{"chemin": "2026/Contrat/x.pdf"}`.

Réponse 200 :

```json
{
  "document": 12,
  "titre": "Facture Alpha",
  "dossier": "2026/Facture/Alpha SA",
  "classable": true,
  "manques": [],
  "proposition": {
    "type": "Facture", "emetteur": "Alpha SA", "date": "2026-01-15",
    "titre": "Facture Alpha", "dossier": "2026/Facture/Alpha SA",
    "score": 0.91, "confiance": 91, "source": "regle", "preuve": "…",
    "suggestions": [], "statut": "valide", "manques": []
  }
}
```

`classable` vaut vrai seulement si le type, l'émetteur **et** la date sont connus. Les manques sont
nommés dans `manques` (`emetteur`, `date`).

Refus nommés : 400 (document/chemin absent), 401 (jeton), 403 (document hors dossiers), 404 (chemin
inconnu).

## POST /api/v1/classification/dossier

Corps : `{"dossier": "2026/Contrat", "limite": 100}` (`limite` bornée à 200).

Réponse 200 : agrégat réel des pièces lisibles du dossier —

```json
{
  "dossier": "2026/Contrat", "total": 3, "analyses": 3, "tronque": false,
  "type_dominant": "Contrat", "emetteur_dominant": "Beta SA",
  "types": [{"nom": "Contrat", "total": 2}],
  "emetteurs": [{"nom": "Beta SA", "total": 1}],
  "sans_type": 0, "sans_emetteur": 1, "sans_date": 1,
  "documents": [{"document": 12, "titre": "…", "type": "Contrat",
                  "emetteur": "Beta SA", "date": "2026-02-01",
                  "confiance": 91, "classable": true, "manques": []}]
}
```

`tronque` est vrai quand le dossier contient plus de pièces que la limite demandée. Un dossier hors
des droits du compte rend `total: 0` et `documents: []` (aucune fuite).

## Oracle

`tests/php/Jonctions/ApiClassificationTest.php` : pièce par identifiant et par chemin, corps JSON,
manques nommés, 403 hors dossiers, agrégat de dossier, dossier refusé, borne `limite`, 400/401.
