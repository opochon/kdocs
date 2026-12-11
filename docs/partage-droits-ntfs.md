# Droits du partage (NTFS/AD) et « site conteneur »

## Ce que GEDv2 connaît aujourd'hui

- **Un seul fonds** (une bibliothèque) et une **arborescence de dossiers** : il n'existe pas de
  « site conteneur » SharePoint. Les niveaux sont portés par le dossier : `lire`, `deposer`,
  `modifier`, `gerer` (`Ged\Securite\DroitsDossiers`).
- Les droits sont **par dossier**, avec héritage du parent et **refus explicite par défaut**. Il n'y a
  pas d'ACL par fichier : un fichier hérite du dossier qui le contient.
- Le partage Windows (NTFS/AD) est donc **une source externe** : ses ACL ne sont pas lues par le
  produit aujourd'hui. C'est ce que l'outil ci-dessous commence à combler.

## Lecture (livrée)

```
php tools/lire-droits-partage.php --chemin="C:\ged-local\fonds" [--json]
```

- `Ged\Securite\AclNtfs::lire()` parcourt les dossiers et lit `icacls` (lecture seule, aucun `Set-Acl`) ;
- pour chaque entrée : compte ou groupe, masques NTFS, héritage, et **niveau GEDv2 proposé** :
  `FullControl` → `gerer`, `Modify/Write` → `modifier`, `Read/Execute` → `lire`, `Deny` → `refus` ;
- les groupes AD sont **nommés**, pas développés : connaître leurs membres exige un accès LDAP/AD,
  qui reste une décision et un identifiant d'exploitation.

Un dossier « Clients » réel rend par exemple :

```
Clients
  DOMAINE\Avocats          (OI)(CI)(M)    modifier
  DOMAINE\Stagiaires       (OI)(CI)(RX)   lire
  BUILTIN\Administrateurs  (OI)(CI)(F)    gerer (hérité)
```

## Ce qui reste à décider avant d'appliquer

1. **Correspondance des identités** : compte AD → compte GEDv2, groupe AD → groupe GEDv2. Un groupe
   AD non mappé ne doit jamais devenir un droit implicite.
2. **Périmètre** : appliquer aux dossiers existants seulement, ou aussi aux nouveaux dossiers créés
   hors GED (veille) ? Le dossier fait foi : une règle posée par l'outil doit être datée et traçable.
3. **Refus** : un `Deny` NTFS devient un refus explicite GEDv2 sur le dossier ; l'héritage Windows
   n'est pas copié, il est **recalculé** par la hiérarchie GEDv2.
4. **Partage réseau vs NTFS** : `icacls` lit le NTFS ; les permissions de partage SMB sont un second
   filtre, à lire séparément si le partage est exposé.

## Sensibilité (étiquettes) : droits ou étiquettes ?

Les droits répondent à « **qui** peut ouvrir ce dossier **maintenant** ». Une étiquette de sensibilité
répond à « **ce document est quoi**, et quelles règles le suivent partout » (rétention, export,
impression, partage externe, journalisation). Un dossier par utilisateur (le cas fréquent d'un file
server) est un modèle de droits, pas une classification : deux pièces du même dossier peuvent avoir
des sensibilités différentes, et une pièce peut changer de dossier sans changer de nature.

Proposition de socle, sans inventer de taxonomie :

- étiquette **au niveau fichier** (`sensitivity` dans le `.meta.json`), valeurs à décider
  (`public`, `interne`, `confidentiel`, `secret` par exemple) ;
- **héritage par défaut** du dossier, surcharge possible par fichier ;
- l'étiquette **n'accorde aucun droit** : elle ajoute des contraintes (partage externe refusé,
  export journalisé, filigrane) que les droits de dossier continuent d'appliquer ;
- pas de « site conteneur » : si un jour plusieurs sites sont nécessaires, ils se modéliseront comme
  des racines de dossiers distinctes, pas comme une nouvelle ACL parallèle.
