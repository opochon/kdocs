# Briques navigateur servies en local

Aucun CDN à l'exécution : chaque brique est copiée ici avec sa licence. Ce fichier fixe la version
exacte et la page de documentation qui a servi à écrire le code (règle « lire la documentation
officielle avant de coder »).

| Brique | Version | Licence | Fichiers | Documentation lue |
|---|---|---|---|---|
| PDF.js (pdfjs-dist, Mozilla) | 3.11.174 (déjà vendu au lot V2-05a) | Apache-2.0 | `pdfjs/pdf.min.js`, `pdfjs/pdf.worker.min.js`, `pdfjs/LICENSE` | <https://mozilla.github.io/pdf.js/getting_started/>, API `getDocument`, `GlobalWorkerOptions.workerSrc`, `PDFPageProxy.getViewport`, `PDFPageProxy.render`, `getTextContent` — <https://mozilla.github.io/pdf.js/api/> |
| docx-preview (docxjs, Volodymyr Baydalka) | 0.4.1 | Apache-2.0 | `docx-preview/docx-preview.min.js`, `docx-preview/LICENSE` | README officiel du paquet (`renderAsync(document, bodyContainer, styleContainer, options)`), <https://github.com/VolodymyrBaydalka/docxjs> |
| JSZip | 3.10.2 | MIT (double licence MIT/GPLv3, MIT retenue) | `jszip/jszip.min.js`, `jszip/LICENSE` | <https://stuk.github.io/jszip/documentation/api_jszip.html> — `JSZip` global attendu par docx-preview |
| SheetJS Community Edition | 0.20.3 | Apache-2.0 | `sheetjs/xlsx.full.min.js`, `sheetjs/LICENSE` | <https://docs.sheetjs.com/docs/getting-started/installation/standalone> (distribution officielle `cdn.sheetjs.com`, vendoring recommandé), <https://docs.sheetjs.com/docs/api/parse-options> (`XLSX.read(data, {type:'array'})`), <https://docs.sheetjs.com/docs/api/utilities/html> (`XLSX.utils.sheet_to_html(ws)`) |
| Bootstrap | 5.3.9 | MIT | `bootstrap/bootstrap.min.css`, `bootstrap/bootstrap.bundle.min.js`, `bootstrap/LICENSE` | <https://getbootstrap.com/docs/5.3/getting-started/introduction/> |

## Sources des copies

- PDF.js : déjà présent dans le dépôt (`public/assets/vendor/pdfjs/`), aucun téléchargement.
- docx-preview : paquet npm officiel `docx-preview@0.4.1` (`dist/docx-preview.min.js`).
- JSZip : paquet npm officiel `jszip@3.10.2` (`dist/jszip.min.js`).
- SheetJS : distribution officielle <https://cdn.sheetjs.com/xlsx-0.20.3/xlsx-0.20.3.tgz>
  (`package/dist/xlsx.full.min.js`) — jamais la version npm figée 0.18.5.
- Bootstrap : distribution npm officielle `bootstrap@5.3.9` (`dist/css/bootstrap.min.css`,
  `dist/js/bootstrap.bundle.min.js`), servie par le CDN officiel Bootstrap.

## Notes d'intégration

- docx-preview 0.4.1 attend le global `JSZip` : `jszip.min.js` doit être chargé avant
  `docx-preview.min.js` (les deux sont chargés paresseusement, à la première pièce Word).
- PDF.js 3.11.174 est un build UMD : il expose `globalThis.pdfjsLib`. Le worker doit être servi par
  le même origin (`/assets/vendor/pdfjs/pdf.worker.min.js`) et sa version doit être identique.
- SheetJS est chargé tel quel (`globalThis.XLSX`) ; `sheet_to_html` rend un tableau, jamais du HTML
  fourni par le fichier.
- La CSP de la coque doit autoriser les images et polices `data:`/`blob:` produites par docx-preview
  (les documents Word embarquent leurs images). Demande déposée dans
  `docs/secteurs/recherche-apercu.md`.

## Fluent UI Web Components 3.2.5 et jetons Fluent 2 (@fluentui/tokens 1.0.0-alpha.25)

- Éditeur : Microsoft — licence MIT (https://github.com/microsoft/fluentui/blob/master/LICENSE)
- Fichiers : `fluentui/web-components.min.js` (dist/web-components-all.min.js), `fluentui/fluent-clair.css`
  (variables CSS générées depuis `webLightTheme`).
- Usage : bibliothèque de documents (`/explorateur`) au modèle SharePoint/OneDrive.
