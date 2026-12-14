#!/usr/bin/env python3
"""Classes utilisées (gabarits Twig, JS) sans aucune définition dans les CSS servies."""
import re, sys, pathlib, collections
racine = pathlib.Path(sys.argv[1] if len(sys.argv) > 1 else '.')
css = ''.join(p.read_text(encoding='utf-8', errors='ignore') for p in (racine / 'public/assets/css').glob('*.css'))
definies = set(re.findall(r'\.(-?[A-Za-z_][\w-]*)', re.sub(r'url\([^)]*\)|/\*.*?\*/', '', css, flags=re.S)))
# Classes servant de crochets JS ou d'état sans style, déclarées explicitement :
crochets = set()
f = racine / 'tools/ui/classes-sans-style.txt'
if f.exists():
    # Une ligne = un crochet ou une classe sans style, suivi éventuellement de sa raison après `#`.
    crochets = {l.split('#', 1)[0].strip() for l in f.read_text().splitlines() if l.split('#', 1)[0].strip()}
usage = collections.defaultdict(set)
for p in list((racine / 'templates').rglob('*.twig')) + list((racine / 'public/assets/js').rglob('*.js')) + list((racine / 'src/Ui').rglob('*.php')):
    t = p.read_text(encoding='utf-8', errors='ignore')
    morceaux = re.findall(r'class(?:Name)?\s*=\s*["\']([^"\']+)["\']', t)
    morceaux += re.findall(r'classList\.(?:add|remove|toggle|contains)\(([^)]*)\)', t)
    for m in morceaux:
        m = re.sub(r'\{[{%#].*?[}%#]\}|\$\{[^}]*\}', ' ', m)
        for c in re.findall(r'(?<![\w{$-])([A-Za-z_][\w-]*[A-Za-z0-9_])(?![\w-])', m):
            if c in definies or c in crochets or c in ('if','else','endif','true','false','null','and','or','not','is','in'): continue
            usage[c].add(str(p.relative_to(racine)))
for c in sorted(usage, key=lambda c: -len(usage[c])):
    print(f"{c}\t{len(usage[c])}\t{', '.join(sorted(usage[c])[:3])}")
print(f"TOTAL {len(usage)} classes sans définition", file=sys.stderr)
sys.exit(1 if usage else 0)