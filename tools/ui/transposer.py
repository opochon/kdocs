#!/usr/bin/env python3
"""Transposition MECANIQUE des maquettes .dc.html en gabarits Twig.

Ce transposeur est la copie de travail de `transpile.py` (lot v5-calque). Chaque
maquette `sources/<Ecran>.dc.html` donne `pages/<Ecran>.twig` (ou
`composants/<Nom>.twig` pour Entete/Rail/Piece), et les valeurs de
`donnees/<Ecran>.js` restent le CONTRAT DE DONNEES de l'ecran.

Regles du socle v5 (lot v5-socle-bascule) :

1. Un seul en-tete, un seul rail. Toute page qui recopie un `<header>` ou un
   `<nav aria-label="Menu principal">` le voit remplace par l'inclusion des
   composants communs `Entete` et `Rail`. Aucun gabarit genere ne garde un
   en-tete ou un rail en dur.
2. L'en-tete commun porte la version (`build`) fournie en global par `Ecran`.
3. Les liens, boutons, formulaires et champs sont PARAMETRABLES par le
   fournisseur. Le transposeur derive une cle stable `<ecran>.<libelle>` et
   ecrit `gestes['<cle>'].href|default(<valeur de la maquette>)` (idem pour
   action, method, name, data-testid, id, jeton CSRF). Sans fournisseur de
   gestes, le rendu est exactement celui de la maquette.
   Convention complete : docs/maquette/BRANCHEMENT.md, section « Gestes ».
4. Les inclusions `Entete`/`Rail` sont cablees sur `Contexte` par `Ecran` ;
   le transposer ne fait que les declarer dans `contrat.json`.

Usage :
    python tools/ui/transposer.py <sources> <sortie> [--ecrans A,B]
    python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette

Les fichiers produits portent un en-tete « genere » : ils ne se retouchent
jamais a la main. Une correction se fait dans la maquette source ou ici.
"""
import html as html_lib
import json
import pathlib
import re
import sys
import unicodedata

SRC = pathlib.Path(sys.argv[1] if len(sys.argv) > 1 else 'C:/maquettes-kged/sources')
OUT = pathlib.Path(sys.argv[2] if len(sys.argv) > 2 else 'templates/maquette')
SEULEMENT = None
for i, argument in enumerate(sys.argv[3:], start=3):
    if argument == '--ecrans' and i + 1 < len(sys.argv):
        SEULEMENT = {e.strip() for e in sys.argv[i + 1].split(',') if e.strip()}
OUT.mkdir(parents=True, exist_ok=True)
(OUT / 'donnees').mkdir(exist_ok=True)
(OUT / 'composants').mkdir(exist_ok=True)
(OUT / 'pages').mkdir(exist_ok=True)
rapport = {}

# Identifiant du cadre de chaque ecran (contrat de `Ecrans`/`maquettes.json`).
ECRAN_TESTIDS = {
    'Accueil': 'ecran-accueil', 'ATraiter': 'ecran-a-traiter', 'Main': 'ecran-documents',
    'Recherche': 'ecran-recherche', 'Partages': 'ecran-partages', 'MonEspace': 'ecran-monespace',
    'Workflows': 'ecran-workflows', 'Corbeille': 'ecran-corbeille',
    'Metadonnees': 'ecran-metadonnees', 'Personnes': 'ecran-personnes',
    'DepotSurveille': 'ecran-depot', 'Journaux': 'ecran-journaux',
    'Instantanes': 'ecran-instantanes', 'Archives': 'ecran-archives',
    'Application': 'ecran-application', 'Reglages': 'ecran-reglages',
    'Conflit': 'ecran-conflit', 'Pieces': 'ecran-pieces',
    'BilanImport': 'ecran-bilan-import', 'Fiche': 'ecran-document',
    'Concepteur': 'ecran-concepteur',
}

VERSION = ('{% if build is defined %}<span class="version-build" data-testid="produit-version-maquette" '
           'title="{{ build.titre }}" style="font-size:12px;opacity:.85;margin-left:-8px">'
           '{{ build.libelle }}</span>{% endif %}')

# Bibliotheque de l'ecran Documents : VOLET PROPRE a l'ecran, rendu a cote du rail
# commun par la page Main (lot v5-documents-arbre). Il n'est plus ajoute a la fin du
# rail : le menu commun reste identique aux autres ecrans (R10) et l'arbre est visible
# en haut, sans avoir a traverser la section Administration.
ARBRE_VOLET = (
    '{% if tree is defined and tree %}'
    '<div data-rail-biblio data-testid="volet-arbre" class="rail-biblio" style="width:{{ navW }}px;flex:none;'
    'display:flex;flex-direction:column;min-height:0;background:#fafafa;border-right:1px solid #e0e0e0">'
    '<div style="padding:12px 12px 4px;font-size:12px;font-weight:600;color:#616161;display:flex;align-items:center">'
    'Bibliothèque<button class="k-btn" aria-label="Nouveau dossier" data-testid="{{ gestes[\'main.arbre-nouveau-dossier\'].testid|default(\'arbre-nouveau-dossier\') }}" style="margin-left:auto;height:24px;padding:0 4px">'
    '<svg width="14" height="14" viewBox="0 0 14 14" fill="none" stroke="#424242" stroke-width="1.5" aria-hidden="true"><path d="M7 2v10M2 7h10"/></svg></button></div>'
    '<div role="tree" aria-label="Dossiers" data-testid="explorateur-arbre" style="flex:1;overflow:auto;padding:0 6px 12px">'
    '{% for n in tree %}'
    '<div role="treeitem" class="k-tree" data-ligne-arbre style="{{n.style}}">'
    '<button aria-label="Déplier" style="width:20px;height:20px;border:0;background:transparent;padding:0;display:grid;place-items:center;{{n.chevStyle}}">'
    '<svg width="10" height="10" viewBox="0 0 10 10" fill="none" stroke="#616161" stroke-width="1.5" aria-hidden="true"><path d="{{n.chevPath}}"/></svg></button>'
    '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="M1.5 3.5h4.5l1.5 1.5h7v8h-13z" fill="#ffc83d" stroke="#e0a800"/></svg>'
    '<span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{n.label}}</span>'
    '<span style="margin-left:auto;font-size:12px;color:#707070">{{n.count}}</span>'
    '</div>{% endfor %}'
    '</div></div>{% endif %}'
)


def _slug(texte: str) -> str:
    """Cle lisible et stable : « Exporter (CSV) » -> « exporter-csv »."""
    texte = re.sub(r'<[^>]*>', ' ', texte)
    texte = html_lib.unescape(texte)
    texte = unicodedata.normalize('NFKD', texte).encode('ascii', 'ignore').decode()
    texte = re.sub(r"[’'\"`]", ' ', texte)
    texte = re.sub(r'[^a-zA-Z0-9]+', '-', texte).strip('-').lower()
    return texte[:48].strip('-') or 'element'


def _twig_lit(valeur: str) -> str:
    """Litteral Twig a quotes simples (les valeurs HTML n'en contiennent pas)."""
    return "'" + valeur.replace('\\', '\\\\').replace("'", "\\'") + "'"


class Gestes:
    """Fabrique de cles de gestes : une cle par ecran, suffixe si doublon."""

    def __init__(self, ecran: str):
        self.prefixe = ecran.lower()
        self.vus: dict[str, int] = {}

    def cle(self, libelle: str) -> str:
        base = f'{self.prefixe}.{_slug(libelle)}'
        n = self.vus.get(base, 0) + 1
        self.vus[base] = n
        return base if n == 1 else f'{base}-{n}'


def _attribut(attrs: str, nom: str) -> str | None:
    trouve = re.search(r'(?<![-\w])' + re.escape(nom) + r'="([^"]*)"', attrs)
    return trouve.group(1) if trouve else None


def _remplace_attribut(attrs: str, nom: str, valeur: str) -> str:
    return re.sub(r'(?<![-\w])' + re.escape(nom) + r'="[^"]*"', f'{nom}="{valeur}"', attrs, count=1)


def _ajoute_attribut(attrs: str, nom: str, expression: str) -> str:
    """Ajoute un attribut absent, a la fin de l'ouverture de balise."""
    return attrs + f' {nom}="{expression}"'


def _libelle_apres(body: str, fin_balise: int, balise: str) -> str:
    """Libelle lisible : texte interne, vide si la maquette l'a rendu dynamique."""
    fermeture = body.find(f'</{balise}>', fin_balise)
    if fermeture < 0:
        return ''
    interieur = body[fin_balise:fermeture]
    if '{{' in interieur or '{%' in interieur:
        return ''
    return interieur


def _testid_ou_ajoute(attrs: str, cle: str, defaut: str) -> str:
    """`data-testid` toujours parametrable : l'identifiant de la maquette est le repli."""
    testid = _attribut(attrs, 'data-testid')
    if testid is None:
        return _ajoute_attribut(
            attrs, 'data-testid', "{{ gestes[%s].testid|default(%s) }}" % (_twig_lit(cle), _twig_lit(defaut)))
    if '{{' in testid:
        return attrs
    return _remplace_attribut(
        attrs, 'data-testid', "{{ gestes[%s].testid|default(%s) }}" % (_twig_lit(cle), _twig_lit(testid)))


def _cle_formulaire(attrs: str, ecran: str, gestes: Gestes) -> str:
    """Cle stable d'un formulaire : son `data-testid`, sinon son action, sinon « formulaire ».

    `journaux-filtre` -> `journaux.filtre` (le prefixe de l'ecran est retire),
    `/essai/enregistrer` -> `essai.enregistrer`, sans valeur figee -> suffixe -2, -3.
    """
    testid = _attribut(attrs, 'data-testid')
    if testid is not None and '{{' not in testid:
        base = _slug(testid)
        prefixe = ecran.lower() + '-'
        if base.startswith(prefixe):
            base = base[len(prefixe):]
        return gestes.cle(base)
    action = _attribut(attrs, 'action')
    if action is not None and '{{' not in action:
        segment = action.split('?', 1)[0].rstrip('/').rsplit('/', 1)[-1]
        if segment:
            return gestes.cle(segment)
    return gestes.cle('formulaire')


def parametrer_gestes(body: str, ecran: str) -> str:
    """Rend parametrables liens, boutons, formulaires et champs (repli maquette).

    Une valeur deja Twig (`{{ ... }}`) n'est jamais reecrite : un fournisseur qui
    a branche un geste a la main garde la main. Sans cle `gestes` fournie, le
    rendu est celui de la maquette (valeur par defaut).

    Convention (docs/maquette/BRANCHEMENT.md, section « Gestes ») :

    - lien / bouton : cle `<ecran>.<libelle>`, attributs `href`, `name`, `id`,
      `data-testid` ;
    - formulaire : cle `<ecran>.<slug du data-testid ou de l'action>`, attributs
      `action`, `method`, `id`, `data-testid`, et `csrf` ;
    - champ d'un formulaire : `gestes['<cle formulaire>'].champs.<name>` ;
    - champ isole : `gestes['<ecran>.<name>'].name` ;
    - le `name` d'un jeton CSRF n'est jamais reecrit.

    Les balises sont traitees en UNE passe sur le corps d'origine (positions
    stables), formulaire ouvert / ferme suivi par une pile.
    """
    gestes = Gestes(ecran)
    jetons = re.compile(r'</?form\b[^>]*>|<a\b[^>]*>|<button\b[^>]*>|<input\b[^>]*>')
    pile: list[str] = []
    edits: list[tuple[int, int, str]] = []

    for m in jetons.finditer(body):
        balise = m.group(0)
        bas = balise.lower()
        if bas.startswith('</form'):
            if pile:
                pile.pop()
            continue

        attrs = balise[re.match(r'<[a-zA-Z]+', balise).end():-1]
        if bas.startswith('<form'):
            cle = _cle_formulaire(attrs, ecran, gestes)
            methode = _attribut(attrs, 'method')
            action = _attribut(attrs, 'action')
            if action is None:
                attrs = _ajoute_attribut(attrs, 'action', "{{ gestes[%s].action|default('') }}" % _twig_lit(cle))
            elif '{{' not in action:
                attrs = _remplace_attribut(
                    attrs, 'action', "{{ gestes[%s].action|default(%s) }}" % (_twig_lit(cle), _twig_lit(action)))
            if methode is not None and '{{' not in methode:
                attrs = _remplace_attribut(
                    attrs, 'method', "{{ gestes[%s].method|default(%s) }}" % (_twig_lit(cle), _twig_lit(methode)))
            identifiant = _attribut(attrs, 'id')
            if identifiant is not None and '{{' not in identifiant:
                attrs = _remplace_attribut(
                    attrs, 'id', "{{ gestes[%s].id|default(%s) }}" % (_twig_lit(cle), _twig_lit(identifiant)))
            attrs = _testid_ou_ajoute(
                attrs, cle, _slug(_attribut(attrs, 'data-testid') or cle.split('.', 1)[-1]))
            ouverture = '<form' + attrs + '>'
            # Un formulaire POST sans jeton recoit le CSRF de la session (repli vide en mesure).
            if methode is not None and methode.lower() == 'post':
                fermeture = body.find('</form>', m.end())
                interieur = body[m.end():fermeture] if fermeture > 0 else ''
                if 'csrf' not in interieur.lower():
                    ouverture += ('<input type="hidden" name="csrf" '
                                  'value="{{ gestes[%s].csrf|default(csrf|default(\'\')) }}">' % _twig_lit(cle))
            edits.append((m.start(), m.end(), ouverture))
            pile.append(cle)
            continue

        if bas.startswith('<input'):
            nom = _attribut(attrs, 'name')
            if nom is None or '{{' in nom:
                continue
            if nom.lower() == 'csrf':
                # Le jeton garde son name ; seule sa valeur se branche sur le formulaire.
                valeur = _attribut(attrs, 'value')
                if valeur is not None and '{{' not in valeur:
                    cle = pile[-1] if pile else gestes.cle(nom)
                    attrs = _remplace_attribut(
                        attrs, 'value', "{{ gestes[%s].csrf|default(%s) }}" % (_twig_lit(cle), _twig_lit(valeur)))
                edits.append((m.start(), m.end(), '<input' + attrs + '>'))
                continue
            # Un nom de champ qui n'est pas un identifiant Twig (`documents[]`, `a[b]`) garde la
            # notation crochets : `.champs.documents[]` serait une syntaxe invalide.
            if pile:
                cle = pile[-1]
                if re.fullmatch(r'[A-Za-z_][A-Za-z0-9_-]*', nom):
                    remplacement = "{{ gestes[%s].champs.%s|default(%s) }}" % (_twig_lit(cle), nom, _twig_lit(nom))
                else:
                    remplacement = "{{ gestes[%s].champs[%s]|default(%s) }}" % (_twig_lit(cle), _twig_lit(nom), _twig_lit(nom))
            else:
                cle = gestes.cle(nom)
                remplacement = "{{ gestes[%s].name|default(%s) }}" % (_twig_lit(cle), _twig_lit(nom))
            attrs = _remplace_attribut(attrs, 'name', remplacement)
            identifiant = _attribut(attrs, 'id')
            if identifiant is not None and '{{' not in identifiant:
                attrs = _remplace_attribut(
                    attrs, 'id', "{{ gestes[%s].id|default(%s) }}" % (_twig_lit(cle), _twig_lit(identifiant)))
            edits.append((m.start(), m.end(), '<input' + attrs + '>'))
            continue

        balise_nom = 'a' if bas.startswith('<a') else 'button'
        libelle = _attribut(attrs, 'aria-label') or _libelle_apres(body, m.end(), balise_nom)
        if not libelle or '{{' in libelle or '{%' in libelle:
            continue
        cle = gestes.cle(libelle)
        if balise_nom == 'a':
            href = _attribut(attrs, 'href')
            if href is not None and '{{' not in href:
                attrs = _remplace_attribut(
                    attrs, 'href', "{{ gestes[%s].href|default(%s) }}" % (_twig_lit(cle), _twig_lit(href)))
        else:
            nom = _attribut(attrs, 'name')
            if nom is not None and '{{' not in nom:
                attrs = _remplace_attribut(
                    attrs, 'name', "{{ gestes[%s].name|default(%s) }}" % (_twig_lit(cle), _twig_lit(nom)))
        attrs = _testid_ou_ajoute(attrs, cle, _slug(libelle))
        identifiant = _attribut(attrs, 'id')
        if identifiant is not None and '{{' not in identifiant:
            attrs = _remplace_attribut(
                attrs, 'id', "{{ gestes[%s].id|default(%s) }}" % (_twig_lit(cle), _twig_lit(identifiant)))
        edits.append((m.start(), m.end(), '<' + balise_nom + attrs + '>'))

    # Application a l'envers : chaque position reste celle du corps d'origine.
    for debut, fin, remplacement in reversed(edits):
        body = body[:debut] + remplacement + body[fin:]
    return body


def parametrer_entete(body: str) -> str:
    """En-tête commun : version, recherche GET, Nouveau, cloche, initiales."""
    # Le cadre commun est identifié par `header.top` (R11, e2e du cadre) ; il
    # n'existe qu'UNE fois par page, y compris sur les écrans transposés.
    body = body.replace(
        '<header style="height:48px;',
        '<header class="top" data-testid="entete" style="height:48px;', 1)
    if 'produit-version-maquette' not in body:
        body = body.replace(
            '<span style="font-weight:600;font-size:16px">K-GED</span>',
            '<span style="font-weight:600;font-size:16px">K-GED</span>' + VERSION, 1)

    # La recherche de la maquette est un <label> ; le cadre commun en fait un
    # formulaire GET /recherche dont l'action et le nom du champ sont parametrables.
    body = body.replace(
        '<label style="flex:1;max-width:560px;margin:0 auto;display:flex;align-items:center;gap:8px;height:32px;background:#fff;border-radius:4px;padding:0 10px;color:#616161">',
        '<form method="get" action="{{ gestes[\'entete.recherche-globale\'].action|default(\'/recherche\') }}" role="search" data-testid="recherche-globale" style="flex:1;max-width:560px;margin:0 auto;display:flex">'
        '<label style="display:flex;align-items:center;gap:8px;height:32px;background:#fff;border-radius:4px;padding:0 10px;color:#616161;flex:1">', 1)
    if 'entete.recherche-globale' in body:
        body = body.replace('</label>', '</label></form>', 1)
    body = body.replace(
        'placeholder="Rechercher dans tous les documents" style="border:0;outline:0;flex:1;font:inherit;color:#242424;min-width:0">',
        'placeholder="Rechercher dans tous les documents" '
        'name="{{ gestes[\'entete.recherche-globale\'].champs.q|default(\'q\') }}" '
        'data-testid="{{ gestes[\'entete.recherche-globale\'].testid|default(\'recherche-globale-champ\') }}" '
        'style="border:0;outline:0;flex:1;font:inherit;color:#242424;min-width:0">', 1)

    # « Nouveau ou charger » : un lien, pas un bouton sans destination.
    body = body.replace(
        '<button aria-label="Nouveau ou charger" style="height:32px;border:0;border-radius:4px;background:rgba(255,255,255,.16);color:#fff;font:inherit;padding:0 10px;display:flex;align-items:center;gap:6px;cursor:pointer">',
        '<a href="{{ gestes[\'entete.nouveau\'].href|default(\'/deposer\') }}" aria-label="Nouveau ou charger" '
        'data-testid="{{ gestes[\'entete.nouveau\'].testid|default(\'entete-nouveau\') }}" '
        'style="height:32px;border:0;border-radius:4px;background:rgba(255,255,255,.16);color:#fff;font:inherit;padding:0 10px;display:flex;align-items:center;gap:6px;cursor:pointer;text-decoration:none">', 1)
    body = body.replace(
        '<path d="M7 2v10M2 7h10"/></svg>Nouveau</button>',
        '<path d="M7 2v10M2 7h10"/></svg>Nouveau</a>', 1)

    body = body.replace(
        '<button aria-label="Notifications" style="width:32px;height:32px;border:0;background:transparent;display:grid;place-items:center;cursor:pointer">',
        '<button aria-label="Notifications" data-testid="{{ gestes[\'entete.notifications\'].testid|default(\'entete-notifications\') }}" '
        'style="width:32px;height:32px;border:0;background:transparent;display:grid;place-items:center;cursor:pointer">', 1)

    body = body.replace(
        'display:grid;place-items:center;font-weight:600;font-size:13px">OP</span>',
        'display:grid;place-items:center;font-weight:600;font-size:13px" '
        'data-testid="entete-initiales">{{ initiales|default(\'OP\') }}</span>', 1)
    return body


def parametrer_rail(body: str) -> str:
    """Rail commun : identifiant serveur, element actif, Administration repliee,
    plus de « Mes reglages » en pied. Le rail ne porte AUCUNE rubrique d'ecran :
    le volet Bibliotheque de Documents est une colonne propre a la page Main."""
    body = body.replace(
        '<nav aria-label="Menu principal"',
        '<nav class="rail" data-testid="menu" aria-label="Menu principal"', 1)

    # L'etat actif est porte par `aria-current` + la feuille du composant, jamais
    # par un style en ligne : R10 compare le rail des ecrans apres avoir neutralise
    # `aria-current`. La detection par style reste pour les valeurs de maquette.
    lien = ('<a href="{{m.href}}" data-testid="{{m.testid}}"'
            '{% if m.actif|default(false) or (m.style is defined and \'box-shadow:inset 3px 0\' in m.style) %} aria-current="page"{% endif %}'
            ' style="{{m.style}}">')
    body = body.replace('<a href="{{m.href}}" style="{{m.style}}">', lien)
    # Le compteur est un element du composant (`class="compte"`), pas un style nu :
    # la feuille Fluent le dimensionne sur toutes les pages transposees.
    body = body.replace('<span style="{{m.badgeStyle}}">', '<span class="compte" style="{{m.badgeStyle}}">')

    # Groupe Administration : une seule entree repliee (verdict v5).
    body = body.replace(
        '<div style="margin:10px 16px 4px;padding-top:10px;border-top:1px solid #e0e0e0;font-size:12px;font-weight:600;color:#616161">Administration</div>',
        '<details class="rail-admin" open style="margin:0"><summary data-testid="menu-administration" '
        'style="list-style:none;margin:10px 16px 4px;padding-top:10px;border-top:1px solid #e0e0e0;font-size:12px;'
        'font-weight:600;color:#616161;cursor:pointer">Administration</summary>', 1)
    body = re.sub(
        r'(<sc-for list="\{\{\s*admin\s*\}\}"[\s\S]*?</sc-for>)',
        r'\1</details>', body, count=1)

    # Pied « Mes reglages » : la maquette v5 le place dans le menu du compte.
    body = re.sub(
        r'<div style="margin-top:auto;border-top:1px solid #e0e0e0;padding-top:6px">\s*<sc-for list="\{\{\s*bas\s*\}\}"[\s\S]*?</sc-for>\s*</div>',
        '', body, count=1)

    return body


def parametrer_page(body: str, nom: str, incs: list) -> str:
    """Remplace un en-tete / un rail recopie par les composants communs."""
    if nom in ('Entete', 'Rail', 'Piece'):
        return body

    def inclusion_entete(_m: re.Match) -> str:
        incs.append({'nom': 'Entete', 'props': {}, 'dyn': {}})
        return "{%% include 'composants/Entete.twig' with _inc[%d] only %%}" % (len(incs) - 1)

    def inclusion_rail(_m: re.Match) -> str:
        actif = 'documents' if nom == 'Main' else 'accueil'
        incs.append({'nom': 'Rail', 'props': {'actif': actif}, 'dyn': {}})
        return "{%% include 'composants/Rail.twig' with _inc[%d] only %%}" % (len(incs) - 1)

    body = re.sub(r'<header\b[\s\S]*?</header>', inclusion_entete, body, count=1)
    if nom == 'Main':
        # Lot v5-documents-arbre : le volet Bibliotheque est une COLONNE PROPRE a
        # l'ecran, entre le rail commun et la poignee. Le rail n'est plus modifie ;
        # l'arbre est donc visible en haut, sans traverser la section Administration.
        body = re.sub(
            r'<nav\b[^>]*aria-label="Menu principal"[\s\S]*?</nav>\s*(<div class="k-split"[^>]*></div>)',
            lambda m: inclusion_rail(m) + ARBRE_VOLET + m.group(1),
            body,
            count=1,
        )
    else:
        body = re.sub(r'<nav\b[^>]*aria-label="Menu principal"[\s\S]*?</nav>', inclusion_rail, body, count=1)

    testid = ECRAN_TESTIDS.get(nom)
    if testid and f'data-testid="{testid}"' not in body:
        body = re.sub(r'^(\s*)<div\b', r'\1<div data-testid="' + testid + r'"', body, count=1, flags=re.M)
    return body


for f in sorted(SRC.glob('*.dc.html')):
    nom = f.name.replace('.dc.html', '')
    if SEULEMENT is not None and nom not in SEULEMENT:
        continue
    t = f.read_text(encoding='utf-8')
    css = '\n'.join(re.findall(r'<helmet>\s*<style>(.*?)</style>\s*</helmet>', t, re.S))
    # v5-mesure-tous : la base du visualiseur n'est pas dans <helmet>.
    # Réutiliser le bloc du framework, sans changer le cadre des autres écrans
    # ni dupliquer une règle dans les sources de maquette hors dépôt.
    if nom in ('Accueil', 'Main', 'Fiche', 'MonEspace', 'Instantanes'):
        framework = pathlib.Path(__file__).resolve().parents[2] / 'public/assets/css/fluent-ged.css'
        feuille = framework.read_text(encoding='utf-8')
        debut = feuille.index('/* ---------- v5-mesure-tous :')
        fin = feuille.index('/* ---------- fin v5-mesure-tous ---------- */', debut)
        css += '\n' + feuille[debut:fin]
    if nom == 'Rail':
        # Le groupe Administration est un <details> : masquer le marqueur natif
        # (la maquette validee ne montre que le libelle et le chevron de section).
        # L'entree active est stylée par le composant, pas en ligne (R10).
        css = (css
               + '\ndetails.rail-admin[open] summary::-webkit-details-marker{display:none}'
               + '\n.rail a[aria-current="page"]{background:#ebebeb;font-weight:600;box-shadow:inset 3px 0 #0f6cbd}').strip()
    body = re.search(r'<x-dc>(.*)</x-dc>', t, re.S).group(1)
    body = re.sub(r'<helmet>.*?</helmet>', '', body, flags=re.S)
    script = re.search(r'<script type="text/x-dc"[^>]*data-props=\'([^\']*)\'[^>]*>(.*?)</script>', t, re.S)
    props, code = (json.loads(script.group(1)), script.group(2)) if script else ({}, '')
    incs = []

    if nom == 'Entete':
        body = parametrer_entete(body)
    elif nom == 'Rail':
        body = parametrer_rail(body)
    else:
        body = parametrer_page(body, nom, incs)

    def inc(m):
        name, attrs = m.group(1), m.group(2)
        p = dict(re.findall(r'([a-zA-Z][\w-]*)="([^"]*)"', attrs))
        p.pop('name', None)
        p = {k: v for k, v in p.items() if not k.startswith('hint-')}
        dyn = {k: v[2:-2].strip() for k, v in p.items() if v.startswith('{{')}
        incs.append({'nom': name, 'props': {k: v for k, v in p.items() if k not in dyn}, 'dyn': dyn})
        i = len(incs) - 1
        if dyn:  # composant dans une boucle : rendu par le controleur avec les valeurs de l'iteration
            args = ', '.join(f"'{k}': {e}" for k, e in dyn.items())
            # Main : la vignette d'une ligne porte son titre, son type et la route de la
            # miniature reelle (lot v5-visionneuse-reelle). Le composant Piece ne les
            # deduit pas de l'identifiant ; la page les passe explicitement.
            if nom == 'Main' and name == 'Piece' and dyn.get('echelle') == 'pieceEch':
                args += (", 'titre': r.titre, 'type': r.type, "
                         "'vignette_url': '/documents/' ~ (r.style|ged_id) ~ '/miniature'")
            return "{{ composant('%s', _inc[%d]|merge({%s})) }}" % (name, i, args)
        return "{%% include 'composants/%s.twig' with _inc[%d] only %%}" % (name, i)

    body = re.sub(r'<dc-import name="(\w+)"([^>]*)>\s*</dc-import>', inc, body)
    body = re.sub(r'<sc-for list="\{\{\s*(.*?)\s*\}\}" as="(\w+)"[^>]*>', r'{% for \2 in \1 %}', body)
    body = body.replace('</sc-for>', '{% endfor %}')
    body = re.sub(r'<sc-if value="\{\{\s*(.*?)\s*\}\}"[^>]*>', r'{% if \1 %}', body)
    body = body.replace('</sc-if>', '{% endif %}')
    for b in ('checked', 'selected', 'disabled'):
        body = re.sub(b + r'="\{\{\s*(.*?)\s*\}\}"', r'{% if \1 %}' + b + r'{% endif %}', body)
    actions = re.findall(r'\son([A-Z]\w*)="\{\{\s*(.*?)\s*\}\}"', body)
    body = re.sub(r'\son[A-Z]\w*="\{\{.*?\}\}"', '', body)
    body = re.sub(r'\shint-[\w-]+="[^"]*"', '', body)

    # Les gestes se parametrent APRES la conversion Twig : une valeur deja
    # `{{ ... }}` n'est jamais reecrite, seules les valeurs figees le sont.
    body = parametrer_gestes(body, nom)

    # Le rail fournit un repere stable par entree (`menu-<id>`) au script commun,
    # sur le meme modele que le rail de `layout.twig` (R9/R10).
    if nom == 'Rail':
        code = code.replace("href: href || '#',", "href: href || '#', testid: 'menu-' + id,")

    dossier = OUT / ('composants' if nom in ('Entete', 'Rail', 'Piece') else 'pages')
    dossier.mkdir(exist_ok=True)
    (dossier / f'{nom}.twig').write_text(
        '{# Transpose de maquettes-kged/sources/%s ; ne pas retoucher a la main : regenerer. #}\n<style>%s</style>\n%s'
        % (f.name, css.strip(), body.strip()), encoding='utf-8')
    (OUT / 'donnees' / f'{nom}.js').write_text(code, encoding='utf-8')
    rapport[nom] = {'props': props, 'inclusions': incs, 'actions': [a[1] for a in actions]}

chemin_contrat = OUT / 'contrat.json'
if SEULEMENT is not None and chemin_contrat.is_file():
    # Transposition ciblee : on ne perd pas les inclusions des autres ecrans.
    ancien = json.loads(chemin_contrat.read_text(encoding='utf-8'))
    if isinstance(ancien, dict):
        ancien.update(rapport)
        rapport = ancien
chemin_contrat.write_text(json.dumps(rapport, ensure_ascii=False, indent=1), encoding='utf-8')
print(len(rapport), 'maquettes transposees dans', OUT)
