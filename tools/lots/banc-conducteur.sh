#!/usr/bin/env bash
# Banc du conducteur : deux faux lots (un vert, un rouge) sur un dépôt git TEMPORAIRE.
# Ne touche ni /srv/lots, ni /srv/ged.git, ni /srv/ged-k2, ni aucune base : tout vit dans $BANC.
#
#   tools/lots/banc-conducteur.sh | tee /srv/lots/preuve-conducteur.log
#
# Prouve : FAIT en milieu de ligne ; vendor en lien refusé ; vert -> train -> main ; rouge renvoyé
# avec sa cause (à la preuve, puis par le train pour un lot qui casse la suite complète) ;
# relances puis BLOQUE + ESCALADE ; priorités 0/1/2 sur 4 tickets ; garde ; installation vs manifeste.
set -uo pipefail
OUTILS="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RACINE_DEPOT="$(cd "$OUTILS/../.." && pwd)"
BANC="$(mktemp -d /tmp/banc-conducteur.XXXXXX)"
export KGED_LOTS="$BANC/lots" KGED_OUTILS="$OUTILS" KGED_PORTE_POLL=3
export KGED_CENTRAL="$BANC/central.git" KGED_VENDOR_REF=none KGED_ENV_FILE=/nonexistent
export KGED_TRAIN_DELAI=0 KGED_PUSH_CRED="$BANC/sans-identifiant"
unset KGED_ETAT KGED_FILE KGED_JOURNAL KGED_ESCALADE
source "$OUTILS/conducteur-lib.sh"
mkdir -p "$KGED_LOTS" "$KGED_ETAT"
ETAT="$OUTILS/etat.sh"
GI=(-c user.name=banc -c user.email=banc@k-ged.invalid)
echec=0
ok()  { echo "OK     : $*"; }
ko()  { echo "ÉCHEC  : $*"; echec=$((echec+1)); }
verifie() { local msg="$1"; shift; if "$@"; then ok "$msg"; else ko "$msg"; fi; }
titre() { echo; echo "######## $* ########"; }

echo "banc du conducteur — $(kg_iso) — dossier $BANC"
echo "outils : $OUTILS ($(git -C "$RACINE_DEPOT" rev-parse --short HEAD))"

# ---------------------------------------------------------------- dépôt factice
titre "0. dépôt git temporaire (central nu + copie de travail + 3 lots)"
git init -q --bare "$BANC/central.git"
git init -q -b main "$BANC/dev"
cd "$BANC/dev"
mkdir -p tests/php src
cat > tests/php/DemoTest.php <<'PHP'
<?php
final class DemoTest extends \PHPUnit\Framework\TestCase
{
    public function testUn(): void { $this->assertSame(1, 1); $this->assertSame(2, 2); }
    public function testDeux(): void { $this->assertTrue(true); }
}
PHP
cat > tests/echecs-connus.txt <<'TXT'
# quarantaine du banc
Ged\Tests\ConnuTest::testConnu | proprietaire=banc | expire=2099-01-01 | raison=échec connu du banc
TXT
# Suite « complète » factice : écrit un junit ; échec connu toujours là ; échec nouveau si src/piege.txt existe.
cat > tests/suite.sh <<'SH'
#!/bin/bash
{
echo '<?xml version="1.0"?><testsuites><testsuite name="banc">'
echo '<testcase class="Ged\Tests\DemoTest" name="testUn"/>'
echo '<testcase class="Ged\Tests\ConnuTest" name="testConnu"><failure>connu</failure></testcase>'
[ -f src/piege.txt ] && echo '<testcase class="Ged\Tests\NouveauTest" name="testPiege"><failure>casse la suite complète</failure></testcase>'
echo '</testsuite></testsuites>'
} > "$KGED_JUNIT"
exit 0
SH
cat > tests/cible.sh <<'SH'
#!/bin/bash
[ -f src/rouge.txt ] && { echo "test ciblé rouge : src/rouge.txt"; exit 1; }
echo "tests ciblés verts"
SH
echo base > src/base.txt
git add -A . && git "${GI[@]}" commit -q -m "banc: base" && git remote add central "$BANC/central.git" && git push -q central main
for L in banc-vert banc-rouge banc-piege; do git worktree add -q -b "lot/$L" "$KGED_LOTS/$L" main; done
# lot vert : ajoute un fichier et un NOUVEAU test (une assertion de plus, aucune ligne existante touchée)
( cd "$KGED_LOTS/banc-vert" && echo vert > src/vert.txt && cat >> tests/php/DemoTest.php <<'PHP'
// ajout du lot vert
final class VertTest extends \PHPUnit\Framework\TestCase
{
    public function testTrois(): void { $this->assertSame(3, 3); }
}
PHP
  git add src/vert.txt tests/php/DemoTest.php && git "${GI[@]}" commit -q -m "banc-vert: ajoute src/vert.txt et un test" )
# lot rouge : retire une assertion (la revue des tests doit le refuser)
( cd "$KGED_LOTS/banc-rouge" && echo rouge > src/rouge.txt && sed -i 's/ \$this->assertSame(2, 2);//' tests/php/DemoTest.php \
  && git add src/rouge.txt tests/php/DemoTest.php && git "${GI[@]}" commit -q -m "banc-rouge: retire une assertion" )
# lot piège : preuve ciblée verte, mais casse la suite complète une fois dans le train
( cd "$KGED_LOTS/banc-piege" && echo piege > src/piege.txt && git add src/piege.txt && git "${GI[@]}" commit -q -m "banc-piege: ajoute src/piege.txt" )
export KGED_CMD_BASE=true KGED_CMD_STAN=true KGED_CMD_BASE_TRAIN=true KGED_CMD_BASE_TRAIN_SUPPR=true
export KGED_CMD_TESTS='bash tests/cible.sh'
export KGED_CMD_SUITE='bash tests/suite.sh'
ok "dépôt prêt : main=$(git -C "$BANC/central.git" rev-parse --short main), 3 lots"

# ---------------------------------------------------------------- 1. FAIT
titre "1. « FAIT » reconnu en milieu de ligne (défaut des lanceurs actuels)"
E="$BANC/etat.md"
printf '%s\n' "2026-12-17 14:02 étape 3 finie — FAIT banc-vert : résumé" > "$E"
verifie "FAIT après date et tiret long" "$OUTILS/fait.sh" banc-vert "$E"
printf '%s\n' "résultat du jour ; FAIT banc-vert : ok, reste rien" > "$E"
verifie "FAIT au milieu d'une phrase" "$OUTILS/fait.sh" banc-vert "$E"
printf '%s\n' "FAIT vert : id court sans le préfixe de lot" > "$E"
verifie "id court (cl-/dc- omis) reconnu" "$OUTILS/fait.sh" cl-vert "$E"
printf '%s\n' "FAIT banc-verte : autre lot" "pas encore fait banc-vert" > "$E"
verifie "autre lot au nom proche refusé" bash -c '! "$0" banc-vert "$1"' "$OUTILS/fait.sh" "$E"
printf '%s\n' "2026-12-18 10:11:55 relance 1/2 : INACHEVE abc : l'agent est sorti sans ligne « FAIT banc-vert »" "BLOQUÉ banc-vert à 10:12 : BLOQUE cl-banc-vert abc : FAIT sans journal" > "$E"
verifie "ligne du lanceur citant FAIT : pas un FAIT d'agent" bash -c '! "$0" banc-vert "$1"' "$OUTILS/fait.sh" "$E"
verifie "fichier absent : pas de FAIT" bash -c '! "$0" banc-vert /nonexistent' "$OUTILS/fait.sh"

# ---------------------------------------------------------------- 2. vendor en lien
titre "2. vendor en lien symbolique refusé"
mkdir -p "$BANC/vrai-vendor/composer" && ln -s "$BANC/vrai-vendor" "$KGED_LOTS/banc-vert/vendor"
"$OUTILS/preuve.sh" banc-vert --racine "$KGED_LOTS/banc-vert" --journal "$BANC/preuve-vendor.log" > "$BANC/sortie-vendor.txt" 2>&1; code=$?
cat "$BANC/sortie-vendor.txt"
verifie "preuve refusée (code 1) sur vendor en lien" test "$code" -eq 1
verifie "cause nommée : vendor" grep -q "PREUVE_ROUGE .*vendor" "$BANC/sortie-vendor.txt"
rm "$KGED_LOTS/banc-vert/vendor"   # lien d'essai du banc (dans le dossier temporaire)
# la copie réelle, elle, est acceptée
mkdir -p "$KGED_LOTS/banc-vert/vendor/composer"
verifie "vendor copié (dossier réel) non refusé" bash -c 'source "$0"; ! kg_vendor_refuser "$1" 2>/dev/null' "$OUTILS/conducteur-lib.sh" "$KGED_LOTS/banc-vert"
rm -rf "$KGED_LOTS/banc-vert/vendor"

# ---------------------------------------------------------------- 3. preuves par la sortie d'agent
titre "3. sortie d'agent : preuve jouée par le lanceur (vert, rouge, piège)"
for L in banc-vert banc-rouge banc-piege; do
    printf '%s\n' "2026-12-17 15:00 — FAIT $L : fini" > "$KGED_LOTS/ETAT-$L.md"
    printf 'faux objectif du lot %s\nBloque : x\n' "$L" > "$BANC/obj-$L.txt"
    "$ETAT" "$L" EN_COURS "depot=$KGED_LOTS/$L" >/dev/null
done
"$OUTILS/sortie-agent.sh" banc-vert "$BANC/obj-banc-vert.txt" "$KGED_LOTS/ETAT-banc-vert.md" > "$BANC/s1.txt" 2>&1; c1=$?
"$OUTILS/sortie-agent.sh" banc-piege "$BANC/obj-banc-piege.txt" "$KGED_LOTS/ETAT-banc-piege.md" > "$BANC/s3.txt" 2>&1; c3=$?
"$OUTILS/sortie-agent.sh" banc-rouge "$BANC/obj-banc-rouge.txt" "$KGED_LOTS/ETAT-banc-rouge.md" > "$BANC/s2.txt" 2>&1; c2=$?
echo "--- journal de preuve du lot vert"; cat "$KGED_LOTS/preuve-banc-vert.log"
echo "--- journal de preuve du lot rouge"; cat "$KGED_LOTS/preuve-banc-rouge.log"
for f in s1 s2 s3; do tail -n 1 "$BANC/$f.txt"; done
verifie "lot vert : code 0, PREUVE_VERTE <sha>" bash -c 'grep -qE "^PREUVE_VERTE [0-9a-f]{40}" "$0" && [ "$1" -eq 0 ]' "$KGED_LOTS/preuve-banc-vert.log" "$c1"
verifie "lot vert : état ACCEPTE avec son sha" bash -c '[ "$("$0" --lire banc-vert etat)" = ACCEPTE ] && [ "$("$0" --lire banc-vert commit)" = "$(git -C "$1" rev-parse HEAD)" ]' "$ETAT" "$KGED_LOTS/banc-vert"
verifie "lot rouge : code 10 (à relancer), PREUVE_ROUGE" bash -c 'grep -q "^PREUVE_ROUGE [0-9a-f]\{40\} : revue des tests" "$0" && [ "$1" -eq 10 ]' "$KGED_LOTS/preuve-banc-rouge.log" "$c2"
verifie "lot rouge : cause nommée dans l'état JSON" bash -c '"$0" --lire banc-rouge cause | grep -q "revue des tests"' "$ETAT"
verifie "lot piège : preuve ciblée verte, ACCEPTE" bash -c '[ "$("$0" --lire banc-piege etat)" = ACCEPTE ]' "$ETAT"
echo "--- rejeu du lot vert sur le même commit"
"$OUTILS/sortie-agent.sh" banc-vert "$BANC/obj-banc-vert.txt" "$KGED_LOTS/ETAT-banc-vert.md" | tee "$BANC/rejeu.txt"
verifie "commit déjà jugé vert : pas de rejeu" grep -q "déjà jugé vert" "$BANC/rejeu.txt"
echo "--- le lot rouge, relancé sans nouveau commit : 2 relances puis BLOQUE"
"$OUTILS/sortie-agent.sh" banc-rouge "$BANC/obj-banc-rouge.txt" "$KGED_LOTS/ETAT-banc-rouge.md" 2>&1 | tail -1; r2=$?
"$OUTILS/sortie-agent.sh" banc-rouge "$BANC/obj-banc-rouge.txt" "$KGED_LOTS/ETAT-banc-rouge.md" 2>&1 | tail -1
verifie "lot rouge : BLOQUE après 2 relances" bash -c '[ "$("$0" --lire banc-rouge etat)" = BLOQUE ]' "$ETAT"
verifie "ESCALADE.md porte la ligne du lot BLOQUE" grep -q "banc-rouge" "$KGED_ESCALADE"
verifie "agent sans FAIT : INACHEVE" bash -c 'printf "rien\n" > "$1"; "$0" banc-inachevé x "$1" >/dev/null 2>&1; [ $? -ne 0 ]' "$OUTILS/sortie-agent.sh" "$BANC/vide.md"
verifie "FAIT sans journal de preuve annoncé : INACHEVE" bash -c '
  git -C "$2" worktree add -q -b lot/banc-sansj "$3/banc-sansj" main 2>/dev/null
  printf "FAIT banc-sansj : ok\n" > "$4"; printf "JOURNAL-PREUVE: /nonexistent/preuve.log\n" > "$5"
  "$0" banc-sansj "$5" "$4" --racine "$3/banc-sansj" >/dev/null 2>&1; rc=$?
  [ $rc -eq 10 ] && [ "$("$1" --lire banc-sansj etat)" = INACHEVE ]' "$OUTILS/sortie-agent.sh" "$ETAT" "$BANC/dev" "$KGED_LOTS" "$BANC/etat-sansj.md" "$BANC/obj-sansj.txt"

# ---------------------------------------------------------------- 4. priorités
titre "4. file de porte : priorités 0/1/2, 2 places, relue toutes les 3 s"
P="$OUTILS/porte.sh"; ORD="$BANC/ordre-service.txt"; : > "$ORD"
unite() { echo "$1 $(date +%s%N)" >> "$ORD"; sleep "${2:-4}"; }
export -f unite; export ORD
printf 'objectif ordinaire\n' > "$BANC/o-2.txt"
printf 'objectif\nBloque : a\n' > "$BANC/o-1a.txt"
printf 'objectif\nBloque : a, b, c\n' > "$BANC/o-1c.txt"
printf 'PRIORITAIRE\nobjectif\n' > "$BANC/o-0.txt"
"$P" exec occupe-1 test --prio 2 -- bash -c 'unite occupe-1 8' & sleep 0.3
"$P" exec occupe-2 test --prio 2 -- bash -c 'unite occupe-2 14' & sleep 1
"$P" exec t-arrivee-1 test --objectif "$BANC/o-2.txt" -- bash -c 'unite t-arrivee-1 7' & sleep 0.5
"$P" exec t-bloque-1 test --objectif "$BANC/o-1a.txt" -- bash -c 'unite t-bloque-1 7' & sleep 0.5
"$P" exec t-bloque-3 test --objectif "$BANC/o-1c.txt" -- bash -c 'unite t-bloque-3 7' & sleep 0.5
"$P" exec t-prioritaire test --objectif "$BANC/o-0.txt" -- bash -c 'unite t-prioritaire 7' & sleep 0.5
echo "--- file en attente (ordre de service attendu : prioritaire, bloque-3, bloque-1, arrivee-1)"
"$P" liste | cut -f1-3,6
wait
echo "--- ordre de démarrage réel"; cat "$ORD"
ordre_reel="$(grep -v occupe "$ORD" | awk '{print $1}' | paste -sd' ' -)"
echo "ordre réel : $ordre_reel"
verifie "priorités respectées : 0 puis 1 (3 bloqués avant 1) puis 2" test "$ordre_reel" = "t-prioritaire t-bloque-3 t-bloque-1 t-arrivee-1"
# jamais plus de 2 en même temps : les 2 premiers démarrent à moins de 2 s l'un de l'autre, le suivant après la fin d'un
verifie "2 places : pas de 3e démarrage avant la libération" bash -c '
  t=($(grep -v occupe "$0" | awk "{print \$2}")); [ $(( (${t[2]} - ${t[0]}) / 1000000000 )) -ge 5 ]' "$ORD"
verifie "temps d'attente écrit dans le journal (colonne attente_s)" bash -c 'awk -F"\t" "\$4 ~ /^porte:test\$/ && \$6 ~ /^[0-9]+\$/ && \$6 > 0" "$0" | grep -q t-arrivee-1' "$KGED_JOURNAL"

# ---------------------------------------------------------------- 5. train
titre "5. train automatique : vert dans main, piège renvoyé avec sa cause"
main_avant="$(git -C "$BANC/central.git" rev-parse main)"
echo "main avant : $main_avant"
"$OUTILS/conducteur.sh" --une-fois 2>&1 | tail -30
main_apres="$(git -C "$BANC/central.git" rev-parse main)"
echo "main après : $main_apres"
echo "--- main contient :"; git -C "$BANC/central.git" ls-tree -r --name-only main | grep '^src/'
echo "--- historique de main"; git -C "$BANC/central.git" log --oneline --graph -6 main
verifie "main a avancé en fast-forward" git -C "$BANC/central.git" merge-base --is-ancestor "$main_avant" "$main_apres"
verifie "main != avant" test "$main_avant" != "$main_apres"
verifie "le lot vert est dans main" bash -c 'git -C "$0" cat-file -e main:src/vert.txt' "$BANC/central.git"
verifie "le lot piège n'est PAS dans main" bash -c '! git -C "$0" cat-file -e main:src/piege.txt 2>/dev/null' "$BANC/central.git"
verifie "le lot rouge n'est PAS dans main" bash -c '! git -C "$0" cat-file -e main:src/rouge.txt 2>/dev/null' "$BANC/central.git"
verifie "lot vert : FUSIONNE" bash -c '[ "$("$0" --lire banc-vert etat)" = FUSIONNE ]' "$ETAT"
verifie "lot piège : REFUSE" bash -c '[ "$("$0" --lire banc-piege etat)" = REFUSE ]' "$ETAT"
verifie "lot piège : cause = échec nouveau NouveauTest::testPiege" bash -c '"$0" --lire banc-piege cause | grep -q "NouveauTest::testPiege"' "$ETAT"
verifie "l'échec connu (quarantaine) n'a pas fait rouler le train" bash -c '! "$0" --lire banc-vert cause | grep -q ConnuTest' "$ETAT"
verifie "pas d'identifiant de poussée : état « push en attente » pour le relais M1" bash -c 'grep -q push_en_attente "$0"' "$KGED_ETAT/push-en-attente.json"
verifie "dossier de travail du train retiré (rien ne traîne)" bash -c '! ls -d "$0"/trains/[0-9]*/ 2>/dev/null' "$KGED_LOTS"
verifie "aucune branche train/ dans le dépôt central" bash -c '! git -C "$0" branch | grep -q train/' "$BANC/central.git"
echo "--- 2e train : plus rien d'éligible"
"$OUTILS/train.sh" | tail -1

# ---------------------------------------------------------------- 6. garde
titre "6. garde : signale l'arrêt du conducteur"
export KGED_GARDE_SANS_SYSTEMD=1 KGED_GARDE_AGE_MAX=60
date +%s > "$KGED_ETAT/conducteur.coeur"
verifie "cœur frais : OK" "$OUTILS/garde-conducteur.sh"
echo $(( $(date +%s) - 3600 )) > "$KGED_ETAT/conducteur.coeur"
"$OUTILS/garde-conducteur.sh"; g=$?
verifie "cœur vieux d'une heure : ARRET, code 1" test "$g" -eq 1
"$OUTILS/garde-conducteur.sh" >/dev/null; "$OUTILS/garde-conducteur.sh" >/dev/null
verifie "ARRET écrit une seule fois dans ESCALADE" bash -c '[ "$(grep -c "ARRÊT du conducteur" "$0")" -eq 1 ]' "$KGED_ESCALADE"
date +%s > "$KGED_ETAT/conducteur.coeur"
verifie "le conducteur reprend : panne fermée" "$OUTILS/garde-conducteur.sh"
verifie "boucle du conducteur : un tour bat le cœur" bash -c 'echo 0 > "$1/conducteur.coeur"; "$0" --une-fois >/dev/null 2>&1; [ "$(cat "$1/conducteur.coeur")" -gt 1000 ]' "$OUTILS/conducteur.sh" "$KGED_ETAT"

# ---------------------------------------------------------------- 7. installation
titre "7. installateur : comparaison au manifeste (dossiers d'essai, pas M4)"
I="$BANC/inst"
cd "$RACINE_DEPOT"
INST=("$OUTILS/m4/installer.sh" --bin "$I/bin" --lib "$I/lib" --systemd "$I/systemd")
"${INST[@]}" --verifier | tail -2
verifie "machine vide : écarts détectés (code 1)" bash -c '! "$@" --verifier >/dev/null' "${INST[@]}"
"${INST[@]}" --installer | tail -4
verifie "après installation : conforme" "${INST[@]}" --verifier
echo "# dérive" >> "$I/bin/cl-but"
verifie "dérive de la machine détectée" bash -c '! "$@" --verifier >/dev/null' "${INST[@]}"
"${INST[@]}" --installer | grep -E "INSTALLÉ|CONFORME"
verifie "l'ancien fichier est gardé (jamais supprimé)" bash -c 'ls "$0"/bin/cl-but.avant-* >/dev/null' "$I"

# ---------------------------------------------------------------- bilan
titre "journal du conducteur (journal.tsv)"
cat "$KGED_JOURNAL"
titre "ESCALADE.md"
cat "$KGED_ESCALADE"
titre "états JSON"
for f in "$KGED_ETAT"/*.json; do echo "--- $(basename "$f")"; cat "$f"; done
titre "bilan"
if (( echec == 0 )); then echo "BANC VERT : tous les contrôles passent"; else echo "BANC ROUGE : $echec contrôle(s) en échec"; fi
echo "(dossier du banc conservé : $BANC)"
exit $(( echec > 0 ))
