"""Cinq pièces purement synthétiques, reproductibles avec ReportLab (pip install reportlab)."""
from pathlib import Path
from reportlab.pdfgen import canvas
from reportlab.lib.pagesizes import A4
from reportlab.graphics.barcode import qr
from reportlab.graphics.shapes import Drawing
from reportlab.graphics import renderPDF

ROOT = Path(__file__).parent
W, H = A4


def entete(c, titre, emetteur):
    c.setFillColorRGB(.06, .42, .74)
    c.roundRect(42, H - 85, 30, 30, 5, fill=1, stroke=0)
    c.setFillColorRGB(.14, .14, .14)
    c.setFont('Helvetica-Bold', 13)
    c.drawString(84, H - 67, emetteur)
    c.setFont('Helvetica', 9)
    c.drawString(84, H - 82, 'Rue des Exemples 12 · 1000 Ville fictive')
    c.setFont('Helvetica-Bold', 19)
    c.drawString(42, H - 148, titre)
    c.setFont('Helvetica', 10)
    c.drawString(42, H - 171, 'Date : 04.12.2026')


def lignes(c, contenu, y=620):
    c.setFont('Helvetica', 11)
    for ligne in contenu:
        c.drawString(42, y, ligne)
        y -= 23


def pied(c):
    c.setFont('Helvetica-Bold', 9)
    c.setFillColorRGB(.45, .45, .45)
    c.drawString(42, 28, 'DÉMONSTRATION FICTIVE — sans valeur contractuelle, ne pas payer')
    c.showPage()
    c.save()


def creer(nom, titre, emetteur):
    c = canvas.Canvas(str(ROOT / nom), pagesize=A4, invariant=1)
    c.setTitle(titre + ' — corpus fictif K-GED')
    c.setAuthor('K-GED — données synthétiques')
    entete(c, titre, emetteur)
    return c


c = creer('facture-qr.pdf', 'Facture n° DEMO-4471', 'Atelier Démonstration SA')
lignes(c, ['Destinataire : Société Exemple Fictive', 'Prestation : matériel réseau de démonstration',
           'Échéance : 30 jours · Référence DEMO-10482'])
c.setFillColorRGB(.95, .95, .95)
c.rect(42, 470, 510, 30, fill=1, stroke=0)
c.setFillColorRGB(.14, .14, .14)
lignes(c, ['Désignation                         Quantité          Prix CHF          Montant CHF',
           'Équipement fictif                       1                1 188.07              1 188.07',
           'TVA 8.1 %                                                                                    96.23',
           'TOTAL CHF                                                                               1 284.30'], 480)
c.line(42, 255, 552, 255)
c.setFont('Helvetica-Bold', 12)
c.drawString(42, 230, 'Section paiement — QR DE DÉMONSTRATION')
widget = qr.QrCodeWidget('K-GED:DEMO:FACTURE-4471:CHF:1284.30:NON-PAYABLE')
box = widget.getBounds()
size = box[2] - box[0]
drawing = Drawing(110, 110, transform=[110/size, 0, 0, 110/size, 0, 0])
drawing.add(widget)
renderPDF.draw(drawing, c, 42, 90)
c.setFont('Helvetica', 10)
c.drawString(175, 175, 'Montant : CHF 1 284.30')
c.drawString(175, 155, 'Sans compte bancaire ; QR non payable')
pied(c)

c = creer('courrier-signe.pdf', 'Courrier signé', 'Bureau Exemple Fictif')
lignes(c, ['Madame, Monsieur,', '', 'Nous confirmons la réception de votre dossier de démonstration.',
           'Les pièces fictives seront examinées lors de notre prochain entretien.', '',
           'Avec nos salutations distinguées,', '', 'Camille Exemple — signature fictive'])
p = c.beginPath()
p.moveTo(55, 395)
for x, y in [(65, 420), (75, 380), (90, 418), (100, 400), (125, 412), (140, 397), (175, 408)]:
    p.lineTo(x, y)
c.setStrokeColorRGB(.1, .25, .5)
c.setLineWidth(1.6)
c.drawPath(p)
pied(c)

c = creer('contrat.pdf', 'Contrat de prestations', 'Partenaire Synthétique SA')
lignes(c, ['Entre Société Exemple Fictive et Partenaire Synthétique SA.', '',
           '1. Objet : installation de matériel de démonstration.',
           '2. Durée : du 01.01.2027 au 31.12.2027.',
           '3. Prix : CHF 2 400.00 pour les prestations décrites.',
           '4. Confidentialité : seules des données fictives sont utilisées.', '',
           'Lieu : Ville fictive                 Date : 04.12.2026', '',
           'Signature du mandant :                 Signature du prestataire :'])
c.line(42, 350, 245, 350)
c.line(320, 350, 530, 350)
pied(c)

c = creer('releve.pdf', 'Relevé de compte — novembre 2026', 'Banque de Démonstration Fictive')
lignes(c, ['Compte de simulation DEMO-00001 — aucun IBAN', '',
           'Date                Libellé                                      Débit CHF      Crédit CHF',
           '01.11.2026       Solde initial                                                     5 000.00',
           '14.11.2026       Fournitures fictives                    486.50',
           '28.11.2026       Règlement fictif                                             1 200.00', '',
           'Solde au 30.11.2026 : CHF 5 713.50'])
pied(c)

c = canvas.Canvas(str(ROOT / 'scan-de-travers.pdf'), pagesize=A4, invariant=1)
c.setTitle('Scan de travers — corpus fictif K-GED')
c.setFillColorRGB(.94, .94, .92)
c.rect(0, 0, W, H, fill=1, stroke=0)
c.saveState()
c.translate(10, 0)
c.rotate(3)
entete(c, 'Bon de livraison scanné', 'Entrepôt Exemple Fictif')
lignes(c, ['Pièce fictive numérisée avec inclinaison de 3 degrés.', '',
           'Livraison DEMO-7704', '3 cartons de fournitures de démonstration', '',
           'Réception le 04.12.2026 — exemplaire synthétique'])
c.restoreState()
pied(c)
print('5 PDF synthétiques créés dans', ROOT)
