#!/usr/bin/env python3
"""Transposition MECANIQUE des maquettes .dc.html en gabarits Twig.

Ce transposeur est la copie de travail de `transpile.py` (lot v5-calque). Il ne
reinterprete rien : chaque maquette `sources/<Ecran>.dc.html` donne
`pages/<Ecran>.twig` (ou `composants/<Nom>.twig` pour Entete/Rail/Piece), les
valeurs de `donnees/<Ecran>.js` restent le CONTRAT DE DONNEES de l'ecran.

Usage :
    python tools/ui/transposer.py <sources> <sortie>
    python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette

Les fichiers produits portent un en-tete « genere » : ils ne se retouchent
jamais a la main. Une correction se fait dans la maquette source ou ici.
"""
import json
import pathlib
import re
import sys

SRC = pathlib.Path(sys.argv[1] if len(sys.argv) > 1 else 'C:/maquettes-kged/sources')
OUT = pathlib.Path(sys.argv[2] if len(sys.argv) > 2 else 'templates/maquette')
OUT.mkdir(parents=True, exist_ok=True)
(OUT / 'donnees').mkdir(exist_ok=True)
rapport = {}

for f in sorted(SRC.glob('*.dc.html')):
    t = f.read_text(encoding='utf-8')
    css = '\n'.join(re.findall(r'<helmet>\s*<style>(.*?)</style>\s*</helmet>', t, re.S))
    body = re.search(r'<x-dc>(.*)</x-dc>', t, re.S).group(1)
    body = re.sub(r'<helmet>.*?</helmet>', '', body, flags=re.S)
    script = re.search(r'<script type="text/x-dc"[^>]*data-props=\'([^\']*)\'[^>]*>(.*?)</script>', t, re.S)
    props, code = (json.loads(script.group(1)), script.group(2)) if script else ({}, '')
    incs = []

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
    nom = f.name.replace('.dc.html', '')
    dossier = OUT / ('composants' if nom in ('Entete', 'Rail', 'Piece') else 'pages')
    dossier.mkdir(exist_ok=True)
    (dossier / f'{nom}.twig').write_text(
        '{# Transpose de maquettes-kged/sources/%s ; ne pas retoucher a la main : regenerer. #}\n<style>%s</style>\n%s'
        % (f.name, css.strip(), body.strip()), encoding='utf-8')
    (OUT / 'donnees' / f'{nom}.js').write_text(code, encoding='utf-8')
    rapport[nom] = {'props': props, 'inclusions': incs, 'actions': [a[1] for a in actions]}

(OUT / 'contrat.json').write_text(json.dumps(rapport, ensure_ascii=False, indent=1), encoding='utf-8')
print(len(rapport), 'maquettes transposees dans', OUT)
