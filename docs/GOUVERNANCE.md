# Gouvernance K-GED v2 (17.12.2026)

Adaptée de `K-TIME-GOUVERNANCE/GOUVERNANCE.md` v2. Elle complète la gouvernance allégée du
17.12 (REPRISE.md, « Flux de travail ») et l'audit `docs/rapports/lots/2026-12-17-audit-gouvernance.md`.
Rien ne baisse : aucun test retiré ni affaibli, rouge avant / vert après, contre-expertise à
l'aveugle pour les portes client.

Objectif : « FAIT → dans `main` » en moins de 30 min, au lieu des 1 à 2 h observées le 17.12
(ui1 fini à 10 h 40, intégré à 12 h 05).

---

## 1. Ce qu'on reprend de K-Time v2, et ce qu'on laisse

| K-Time v2 | K-GED v2 |
|---|---|
| L'auteur ne lance pas sa porte, un conducteur la joue | **Repris.** Le lanceur (`dc-but`, `cl-but`) joue lui-même la preuve ciblée à la sortie de l'agent. Le `FAIT` de l'agent ne suffit plus. |
| État en JSON, un seul écrivain | **Repris.** `/srv/lots/etat/<lot>.json`, écrit par le lanceur. Plus de `grep FAIT` (cause du faux « INACHEVÉ » de contre-ro2). |
| Porte complète une fois par train | **Repris.** La suite PHPUnit complète et la fumée Playwright tournent une fois par train, sur la tête du train. |
| Manifeste SHA-256 dépôt ↔ machines | **Repris.** Les lanceurs et le déployeur sont versionnés dans `tools/lots/m4/` (aujourd'hui ils ne sont modifiés que sur M4, par `sed`). |
| Testeur borné à 45 min, verdict lié au sha | **Repris** pour les contre-expertises (portes client uniquement). |
| Relances par commit, escalade nommée | **Repris.** |
| 112 étapes, oracle d'import, instantanés par module | **Laissés** : sans objet pour la GED. La porte ciblée GED = `tests-cibles.sh` sur une base isolée (`gedv2_test_<lot>`). |
| Machine de portes réservée, sans GED ni llama-server | **Conflit** : voir §6. |

---

## 2. Circuit d'un lot

1. Le pilote écrit l'objectif (gabarit de 12 lignes, avec `JOURNAL-PREUVE:`) et crée l'état `CREE`.
2. L'agent code dans `/srv/lots/<lot>`, commite à chaque étape et finit par `FAIT <lot>`.
3. **À la sortie de l'agent, le lanceur** (et non l'agent) :
   - crée ou réutilise `gedv2_test_<lot>` (`base-test.sh`) ;
   - joue `tests-cibles.sh` et `revue-tests.sh` sur le dernier commit ;
   - écrit l'état `PREUVE_VERTE <sha>` ou `PREUVE_ROUGE <sha>`, avec le journal.
4. Preuve rouge : la sortie revient à l'agent, une relance au plus sur le même commit.
5. Preuve verte :
   - lot ordinaire → `ACCEPTE`, il entre dans le train courant ;
   - porte client (RC, pose, mise à jour, droits, import) → contre-expertise à l'aveugle sur le sha
     exact, 45 min au plus, verdict JSON. `OUI` → `ACCEPTE`.
6. Un commit déjà jugé vert ne se rejoue pas.

## 3. Train d'intégration

- Un train regroupe 1 à 4 lots `ACCEPTE`, ou ce qui est prêt toutes les 30 min.
- Branche `train/<date>-<n>` depuis `main` ; les lots y sont appliqués dans l'ordre.
- **Une seule** suite PHPUnit complète (≈ 10 min), sur base isolée, comparée à `tests/echecs-connus.txt`,
  plus la fumée Playwright des écrans touchés.
- Vert → `main` avance en ff, push vers M1 et GitHub, le déployeur sert k-ged2 dans les 5 min.
- Rouge → le lot fautif sort du train (dernier ajouté, ou bissection) et repasse `REFUSE` avec sa
  cause ; les autres restent acceptés.

## 4. État JSON

`/srv/lots/etat/<lot>.json`, écrit atomiquement (`.tmp` + `mv`) par le lanceur ou le train :

```json
{"lot":"ui3","base":"main","commit":"<sha>","etat":"PREUVE_VERTE",
 "preuve":{"base_test":"gedv2_test_ui3","journal":"/srv/lots/preuve-ui3.log","resultat":"vert"},
 "contre_expertise":null,"train":null,"relances_commit":0,"cause":null,"maj":"<iso>"}
```

États : `CREE → EN_COURS → PREUVE_VERTE | PREUVE_ROUGE | INACHEVE → (CONTRE_EXPERTISE) → ACCEPTE
→ DANS_LE_TRAIN → FUSIONNE | REFUSE`. `INACHEVE` = l'agent est sorti sans commit (DeepCode « stream
idle ») : le lanceur commite le travail en cours sous « wip non vérifié » et relance une fois.

## 5. Relances et escalade

- 2 relances au plus par commit ; un nouveau commit remet le compteur à zéro.
- Un lot sans commit utile après 2 relances passe `BLOQUE` et une ligne est ajoutée à
  `/srv/lots/etat/ESCALADE.md` (cause, responsable, heure). Le pilote la traite dans l'heure.

## 6. Ressources sur M4

- 2 bancs en parallèle au plus. Chaque lot tourne sous
  `systemd-run --scope --slice=ged-lots.slice`, avec les plafonds de la tranche (4 CPU, 12 Go au
  total pour la GED).
- Une base `gedv2_test_<lot>` par lot, purgée après 48 h ; le train a la sienne.
- **Conflit avec K-Time v2 §11** (pas de GED ni de llama-server sur la machine de portes). La GED a
  besoin de llama-server (classement, cascade IA). Proposition : les portes K-Time et les lots GED
  partagent M4 par tranches cgroup réservées (`ktime-portes.slice` prioritaire, `ged-lots.slice`
  plafonnée), et llama-server reste dans sa tranche. Si les mesures K-Time se dégradent, les lots GED
  passent sur M3.

## 7. Manifeste

- `tools/lots/m4/` contient `dc-but`, `cl-but`, `k-ged2-deployer`, les unités systemd du conducteur
  et `MANIFESTE.sha256` (SHA-256 de tout ce qui est installé sur M4, scripts du conducteur compris ;
  liste dans `tools/lots/m4/liste.sh`).
- `tools/lots/m4/installer.sh --verifier` (ou `tools/lots/verifier-installation.sh`) compare dépôt,
  manifeste et M4 avant chaque lot ; `--installer` copie ce qui diffère (l'ancien fichier est gardé
  en `.avant-<horodate>`), `--activer` démarre le service et le timer de garde. Un écart suspend les
  nouveaux lots et ajoute une ligne à ESCALADE ; seul le pilote le corrige, dans le dépôt d'abord.
- Toute modification d'un script du conducteur ou d'un lanceur se termine par
  `tools/lots/m4/manifeste.sh` puis commit : le test `ConducteurTest` échoue sinon.

## 8. Cibles (mesurées par `/srv/lots/etat/journal.tsv`)

| Indicateur | 17.12 mesuré | Cible |
|---|---|---|
| Lot UI | 67 min pour 28 min de travail | ≤ 30 min |
| FAIT → preuve jugée | à la main, 10 à 85 min | ≤ 10 min, automatique |
| Accepté → dans `main` | 1 à 2 h | ≤ 30 min (un train) |
| Train complet | — | ≤ 20 min |
| Écart dépôt / M4 | lanceurs hors dépôt | 0 |

## 9. Le conducteur (implémenté)

Scripts dans `tools/lots/`, installés sur M4 dans `/usr/local/lib/kged-conducteur/` (voir §7).
Tout se règle par `KGED_LOTS` (défaut `/srv/lots`), ce qui permet au banc de tourner dans un dossier
temporaire.

| Besoin | Script | Fait |
|---|---|---|
| État JSON atomique, un écrivain | `etat.sh` | verrou flock par lot, `.tmp` + `os.replace`, transitions contrôlées (§4), compteur de relances remis à 0 sur nouveau commit |
| « FAIT » reconnu en milieu de ligne | `fait.sh` | `FAIT <lot>` n'importe où dans la ligne, avec ou sans `cl-`/`dc-`, jamais le préfixe d'un autre lot |
| Preuve à la sortie de l'agent | `sortie-agent.sh` → `preuve.sh` | `revue-tests.sh <merge-base main> HEAD`, base `gedv2_test_<lot>`, `tests-cibles.sh`, PHPStan ; dernière ligne `PREUVE_VERTE <sha>` ou `PREUVE_ROUGE <sha> : cause` ; vendor en lien refusé ; commit déjà vert non rejoué ; travail non commité sauvé en « wip non vérifié » (`git add -u`, jamais `-A`) |
| File de porte | `porte.sh` | un ticket par demande dans `/srv/lots/file/`, priorité 0 (trains, lots `PRIORITAIRE`), 1 (`Bloque : a, b` : plus il bloque, plus tôt), 2 (arrivée) ; 2 places (flock) ; relue toutes les 3 s ; attente écrite dans le journal ; ticket orphelin écarté (renommé `.orphelin`) |
| Train | `train.sh` | éligibles = `ACCEPTE` (porte client : contre-expertise `OUI` liée au sha) ; `train/<MMJJ>-<n>` depuis `main` ; suite complète + `tests/echecs-connus.txt` (aucun échec nouveau, quarantaine expirée = nouveau) + PHPStan ; rouge : bissection, lot fautif `REFUSE` avec sa cause ; vert : push fast-forward sans force vers le dépôt central ; GitHub si `/srv/lots/secrets/github-push` (première ligne = URL de poussée) existe, sinon `etat/push-en-attente.json` pour le relais M1 ; dossier, base et branche du train retirés |
| Boucle et garde | `conducteur.sh`, `garde-conducteur.sh` | service `kged-conducteur` (`Restart=always`) ; train quand 4 lots attendent, ou que le plus ancien attend `KGED_TRAIN_DELAI` s (300), ou qu'un lot `PRIORITAIRE` attend ; le garde (timer 5 min) écrit `ARRÊT` dans ESCALADE.md une fois par panne et échoue |
| Journal, escalade | `etat/journal.tsv`, `etat/ESCALADE.md` | `date lot sha étape durée_s attente_s résultat détail` ; ESCALADE ne fait qu'ajouter |

Relances : le lanceur (`cl-but`, `dc-but`) relance l'agent avec la cause de la preuve rouge, deux fois
au plus par commit, puis `BLOQUE` et ligne d'ESCALADE. Une porte client attend `contre_expertise=OUI` et
`contre_expertise_sha=<commit>` dans l'état JSON (écrits par le pilote ou le testeur : `etat.sh <lot>
ACCEPTE contre_expertise=OUI contre_expertise_sha=<sha>`) ; la ligne `Porte client : oui` de l'objectif la marque.

Preuve du conducteur : `tools/lots/banc-conducteur.sh` (≈ 30 s, test `ConducteurTest` groupe `lent`) joue
deux faux lots (un vert, un rouge) plus un piège qui ne casse que la suite complète, sur un dépôt git
temporaire.

Écarts avec la proposition initiale : le train n'attend pas 30 min pour partir (délai 300 s, réglable) ;
la fumée Playwright du train n'est pas automatisée (suite PHPUnit complète + PHPStan seulement).

## 10. Mise en œuvre

- **Phase 0 (ce soir, RC1)** : le train s'applique dès maintenant aux intégrations en attente (ro3,
  majfix4, garde-base, essentiel2, ui3, multipage), avec une seule suite complète au lieu d'une par
  lot. Les lanceurs entrent dans le dépôt avec leur manifeste.
- **Phase 1 (après la pose Waelti)** : preuve jouée par le lanceur, état JSON, ESCALADE, tranches
  cgroup.
- **Phase 2** : journal et métriques régénérés automatiquement, puis cibles transformées en règles
  après 20 lots mesurés.
