"""Contrôle dans le conteneur jetable de tools/installation-vierge.sh."""
import base64
import json
from pathlib import Path
import subprocess
import sys

import pymupdf as pdf
from playwright.sync_api import sync_playwright

PIECES = {'natif': 'Lavande', 'scan': 'Bergamote'}
LECTEUR = 'lecteur@example.test'


def verifier(condition, detail):
    if not condition:
        raise RuntimeError(detail)


def etape(nom):
    global maillon
    maillon = nom
    print(f'→ {nom}', flush=True)


def fabriquer(nom, mot):
    source = pdf.open()
    for numero in (1, 2):
        page = source.new_page()
        page.insert_text((60, 100), f"FACTURE N° 2026-{45 if nom == 'natif' else 86}     Page {numero}/2\n"
                         "Date : 12.10.2026\nMontant total TTC : 125.00 CHF\n"
                         "Paiement sous trente jours\n"
                         + (mot if numero == 2 else "Prestations"), fontsize=22)
    if nom == 'scan':
        scan = pdf.open()
        for page in source:
            scan.new_page().insert_image(page.rect, pixmap=page.get_pixmap(dpi=180))
        source = scan
        verifier(not any(p.get_text() for p in scan), 'scan avec couche texte')
    return source.tobytes(deflate=True)


def envoyer(page, route, **donnees):
    verifier(page.goto(route).status == 200, f'GET {route}')
    csrf = page.locator('input[name=csrf]').first.input_value()
    retour = page.request.post(route, multipart={'csrf': csrf, **donnees}, max_redirects=0)
    verifier(retour.status == 303, f'POST {route} HTTP {retour.status}')
    return retour.headers['location']


def connexion(navigateur, compte, secret):
    etape(f'connexion {compte}')
    page = navigateur.new_page(base_url='http://127.0.0.1:8080')
    page.set_default_timeout(15000)
    retour = envoyer(page, '/connexion', identifiant=compte, mot_de_passe=secret)
    verifier(retour == '/a-traiter', retour)
    return page


def ingerer(secret):
    etape('ingestion')
    sortie = subprocess.check_output(['php', 'tools/tache.php', 'ingestion', '--tours=10'],
                                     timeout=120, text=True)
    for ligne in sortie.splitlines():
        print(ligne, flush=True)
        bilan = json.loads(ligne)
        verifier(not bilan.get('erreurs'), ligne)
    # Une lecture groupée après le travail réel. Seul le compte de contrôle est ajouté.
    etape('état des travaux et création du lecteur limité')
    donnees = subprocess.check_output(['php', '-r', r"""
        require 'vendor/autoload.php';
        if (getenv('DB_NAME') !== 'gedv2_test') exit(1);
        $pdo = Ged\Base::pdo(new Ged\Config(getcwd()));
        $db = Ged\Socle\BaseYii::connexionPourPdo($pdo);
        $pieces = $db->createCommand('SELECT t.nom_origine, t.etat, t.erreur, t.document_id,
            d.chemin_relatif, r.contenu FROM ingestion_travaux t
            LEFT JOIN documents d ON d.id = t.document_id
            LEFT JOIN recherche_textes r ON r.document_id = d.id')->queryAll();
        $db->createCommand('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)',
            [1 => $argv[1], password_hash($argv[2], PASSWORD_DEFAULT), 'utilisateur'])->execute();
        $id = (int) $db->getLastInsertId();
        (new Ged\Securite\Droits(new Ged\Config(getcwd()), $pdo))->affecterRole('utilisateur', $id);
        $droits = new Ged\Securite\DroitsDossiers($pdo);
        $groupe = $droits->creerGroupe('Lecture limitée', 'utilisateur');
        $droits->ajouterCompteAuGroupe($id, $groupe);
        $droits->poserRegle($droits->assurerDossierPourChemin('2026/Facture/exemple.pdf'), $groupe, 'lire', false);
        echo json_encode($pieces, JSON_THROW_ON_ERROR);
    """, LECTEUR, secret])
    travaux = json.loads(donnees)
    for t in travaux:
        verifier(t['etat'] == 'range' and not t['erreur'], t)
    pieces = {t['nom_origine']: t for t in travaux if t['document_id']}
    verifier(len(travaux) == 6 and len(pieces) == 3, travaux)
    return pieces


def controler(piece, nom, mot):
    etape(f'classement {nom}')
    chemin = piece['chemin_relatif']
    fichier = Path('/fonds') / chemin
    meta = json.loads(Path(str(fichier) + '.meta.json').read_text())
    verifier(chemin.startswith('2026/Facture/') and meta['type'] == 'Facture', chemin)
    verifier(len(pdf.open(fichier)) == 2, chemin)
    etape(f'lecture {nom}')
    if nom == 'scan':
        etape('OCR Tesseract sur les deux pages du scan')
        verifier(meta['ocr']['moteur'] == 'Tesseract' and meta['ocr']['pages'] == 2, meta['ocr'])
    verifier(mot in meta['texte'], meta['texte'])
    etape(f'index plein texte {nom}')
    verifier(mot in piece['contenu'] and mot not in chemin + meta['titre'], mot)


def apercu(page, route, mot):
    etape(f'aperçu {route}')
    reponse = page.goto(route)
    verifier(reponse.status == 200, reponse.status)
    # PDF.js peut rectifier le compteur après chargement. Vérifier aussi le HTML initial.
    verifier('data-pages="2"' in reponse.text(), 'HTML initial sans data-pages="2"')
    pages = page.locator('[data-visionneuse]').get_attribute('data-pages')
    verifier(pages == '2', f'{pages} page(s) annoncée(s), 2 attendues')
    for numero, attendu in enumerate(['Prestations', mot], 1):
        etape(f'rendu PDF.js {route} page {numero}')
        canvas = page.locator(f'[data-testid="visionneuse-canvas-{numero}"][data-rendu="1"]')
        canvas.wait_for(state='visible')
        pixels = canvas.evaluate('c => c.toDataURL().split(",")[1]')
        texte = subprocess.check_output(['tesseract', 'stdin', 'stdout', '-l', 'fra'],
                                        input=base64.b64decode(pixels), timeout=20).decode()
        verifier(attendu in texte, texte)


def recherche(page, mot, identifiant, autorise):
    etape(f'recherche {mot} — {int(autorise)} résultat attendu')
    reponse = page.goto('/recherche?q=' + mot)
    verifier(reponse.status == 200, reponse.status)
    total = json.loads(page.locator('[data-maquette-recherche]').get_attribute('data-maquette-recherche'))['total']
    verifier(total == int(autorise), f'{total} résultat(s)')
    lien = page.locator(f'a[href="/documents/{identifiant}"]')
    if autorise:
        verifier(lien.first.is_visible() and mot in page.locator('[data-extrait]').inner_text(), mot)
    else:
        verifier(lien.count() == 0 and 'FACTURE 2026-' not in reponse.text(), 'facture divulguée')


def chaine(navigateur, admin, secret):
    page = connexion(navigateur, admin, secret)
    for nom, mot in PIECES.items():
        etape(f'dépôt {nom}.pdf')
        fichier = dict(name=nom + '.pdf', mimeType='application/pdf', buffer=fabriquer(nom, mot))
        retour = envoyer(page, '/deposer', **{'fichiers[]': fichier})
        verifier(retour == '/deposer?recu=1', retour)
    pieces = ingerer(secret)
    lecteur = connexion(navigateur, LECTEUR, secret)
    for nom, mot in PIECES.items():
        piece = pieces[nom + '.pdf']
        controler(piece, nom, mot)
        identifiant = piece['document_id']
        route = f'/documents/{identifiant}/apercu'
        apercu(page, route, mot)
        recherche(page, mot, identifiant, True)
        recherche(lecteur, mot, identifiant, False)
        for url in [route, route + '/fichier']:
            etape(f'refus {url}')
            retour = lecteur.request.get(url, max_redirects=0)
            print(f'HTTP {retour.status}', flush=True)
            verifier(retour.status in (403, 404) and b'%PDF' not in retour.body(), retour.status)
        print(f'OK {nom}.pdf — Facture, 2 pages rendues, {mot} retrouvé, droits respectés')


etape('Chromium')
try:
    with sync_playwright() as pilote:
        chaine(pilote.chromium.launch(executable_path='/usr/bin/chromium-headless-shell'), *sys.argv[1:])
except Exception as erreur:
    sys.exit(f'ÉCHEC — {maillon} — {erreur}')
print('CHAÎNE DOCUMENTAIRE : OK')
