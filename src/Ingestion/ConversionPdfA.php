<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Apercu\Outils;

/**
 * Conversion d'un PDF ou d'une image en copie d'archivage PDF/A-2b via Ghostscript, mécanisme natif du
 * produit (doc officielle § 14.7 « Creating a PDF/A document », p. 315-316 de Ghostscript 10.02.1) :
 *
 *   gs -dPDFA=2 -dBATCH -dNOPAUSE -dNOOUTERSAVE -sColorConversionStrategy=RGB -sDEVICE=pdfwrite
 *      -dPDFACompatibilityPolicy=1 -sOutputFile=<copie> --permit-file-read=<srgb.icc>
 *      -f <PDFA_def.ps (ICC absolu)> <source>
 *
 * Le fichier `PDFA_def.ps` livré par Ghostscript (`lib/PDFA_def.ps`) fournit l'OutputIntent ; il est relu et
 * seulement réécrit avec le chemin ABSOLU du profil sRGB (`iccprofiles/srgb.icc`), car un chemin relatif
 * dépend du répertoire courant. Aucune ligne Ghostscript n'est recopiée dans le dépôt.
 *
 * Un échec rend une RAISON nommée (jamais une exception muette) ; l'appelant décide de garder le document.
 * Aucune copie partielle n'est publiée : on écrit dans un temporaire, publié par renommage seulement après
 * contrôle.
 */
final class ConversionPdfA
{
    public const MSG_ABSENT = 'copie d’archivage indisponible : Ghostscript absent';
    public const MSG_FORMAT = 'copie d’archivage indisponible : format non pris en charge';
    public const MSG_ICC = 'copie d’archivage indisponible : profil ICC sRGB introuvable';
    public const MSG_DEF = 'copie d’archivage indisponible : PDFA_def.ps introuvable';
    public const MSG_SORTIE = 'conversion PDF/A refusée : aucune sortie exploitable';
    public const MSG_CHIFFRE = 'conversion PDF/A refusée : le PDF source est chiffré (mot de passe requis)';
    public const MSG_CORROMPU = 'conversion PDF/A refusée : PDF corrompu ou illisible';
    public const MSG_SOURCE = 'copie d’archivage impossible : fichier source introuvable';
    public const MSG_DOSSIER = 'copie d’archivage impossible : dossier de destination non créé';
    public const MSG_PUBLICATION = 'copie d’archivage impossible : publication du fichier refusée';
    public const MSG_DEMARRAGE = 'conversion PDF/A refusée : Ghostscript n’a pas pu démarrer';

    /** Cause d'échec rejouable sans rien changer au document (outil, profil, chemin). */
    public const REPRISE_AUTO = 'auto';

    /** Cause d'échec attachée au document : la rejouer donnera le même résultat. */
    public const REPRISE_JAMAIS = 'jamais';

    /** Ghostscript arrêté après le délai : attaché au document (rejouer donnerait le même blocage). */
    public const MSG_DELAI = 'conversion PDF/A interrompue après %d s : Ghostscript ne terminait pas sur ce fichier';

    private readonly ?string $ghostscript;
    private readonly ?string $profilIcc;
    private readonly ?string $definition;
    private readonly int $delaiS;

    public function __construct(?string $ghostscript = null, ?string $profilIcc = null, ?string $definition = null, ?int $delaiS = null)
    {
        $this->delaiS = max(1, $delaiS ?? (int) (getenv('PDFA_DELAI_S') ?: 120));
        $this->ghostscript = $ghostscript;
        $this->profilIcc = $profilIcc ?? self::trouver([], 'srgb.icc');
        $this->definition = $definition ?? self::trouver([], 'PDFA_def.ps');
    }

    public static function depuis(): self
    {
        return new self(Outils::ghostscript());
    }

    public function disponible(): bool
    {
        return $this->ghostscript !== null;
    }

    /**
     * Classe une raison d'échec : `auto` (cause d'environnement : outil absent, profil ou définition
     * introuvable, chemin non constructible — rejouable après réparation) ou `jamais` (cause attachée au
     * document : chiffré, corrompu, format, autre refus — la rejouer donnerait le même résultat).
     * Un échec `jamais` n'est jamais relancé par le produit, même par le rattrapage.
     */
    public static function reprise(string $raison): string
    {
        $environnement = [
            self::MSG_ABSENT, self::MSG_ICC, self::MSG_DEF, self::MSG_SORTIE, self::MSG_SOURCE,
            self::MSG_DOSSIER, self::MSG_PUBLICATION, self::MSG_DEMARRAGE,
        ];

        return in_array($raison, $environnement, true) ? self::REPRISE_AUTO : self::REPRISE_JAMAIS;
    }

    /**
     * Produit la copie PDF/A-2b de `$source` en `$sortie`. Rend null si la copie est conforme au contrôle
     * partiel, sinon une raison nommée. N'écrit jamais `$sortie` en cas d'échec.
     */
    public function convertir(string $source, string $sortie): ?string
    {
        if (!$this->disponible()) {
            return self::MSG_ABSENT;
        }
        if (!is_file($source)) {
            return self::MSG_SOURCE;
        }
        if ($this->profilIcc === null) {
            return self::MSG_ICC;
        }
        if ($this->definition === null) {
            return self::MSG_DEF;
        }
        $entree = $this->entree($source);
        if ($entree === null) {
            return self::MSG_FORMAT;
        }

        $temporaire = $sortie . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (!is_dir(dirname($temporaire)) && !mkdir(dirname($temporaire), 0775, true) && !is_dir(dirname($temporaire))) {
            return self::MSG_DOSSIER;
        }
        $definition = null;

        try {
            $definition = $this->definitionAdaptee($source);
            // Ghostscript peut omettre l'OutputIntent d'une sortie pourtant valide (constaté sous
            // charge). Un second essai borné évite un échec transitoire ; les autres points du
            // contrôle restent décisifs du premier coup.
            $raison = null;
            foreach ([1, 2] as $essai) {
                @unlink($temporaire);
                $raison = $this->executer($entree, $temporaire, $definition);
                if ($raison !== null) {
                    break;
                }
                $controle = ControlePdfA::controler($temporaire);
                if ($controle['ok']) {
                    $raison = null;
                    break;
                }
                $raison = 'conversion PDF/A refusée : ' . $controle['raison'];
                $points = $controle['points'];
                $seulementIntent = ($points['output_intent_srgb'] ?? true) === false;
                foreach ($points as $nom => $ok) {
                    if ($nom !== 'output_intent_srgb' && $ok !== true) {
                        $seulementIntent = false;
                    }
                }
                if ($essai === 2 || !$seulementIntent) {
                    break;
                }
            }
            if ($raison !== null) {
                return $raison;
            }
            if (!@rename($temporaire, $sortie)) {
                return self::MSG_PUBLICATION;
            }
        } catch (\Throwable $e) {
            return 'copie d’archivage impossible : ' . mb_substr($e->getMessage(), 0, 200);
        } finally {
            if (is_file($temporaire)) {
                @unlink($temporaire);
            }
            if ($entree !== $source && is_file($entree)) {
                @unlink($entree);
            }
            if (is_string($definition) && $definition !== $this->definition && is_file($definition)) {
                @unlink($definition);
            }
        }

        return null;
    }

    /**
     * Le chemin d'entrée réellement remis à Ghostscript : le PDF lui-même, ou un PDF d'une page enveloppant
     * une image (Ghostscript ne lit pas une image seule). Rend null pour un format inconnu.
     */
    private function entree(string $source): ?string
    {
        $debut = (string) file_get_contents($source, false, null, 0, 5);
        if (str_starts_with($debut, '%PDF')) {
            return $source;
        }
        $image = EnveloppeImage::depuis($source);
        if ($image === null) {
            return null;
        }
        // L'enveloppe d'une image va dans le dossier TEMPORAIRE du système, jamais dans le fonds : une
        // coupure entre l'écriture et le nettoyage ne laisse pas un faux PDF dans l'arborescence.
        $temporaire = sys_get_temp_dir() . '/gedv2-pdfa-image-' . bin2hex(random_bytes(6)) . '.pdf';
        if (file_put_contents($temporaire, $image) === false) {
            return null;
        }

        return $temporaire;
    }

    /**
     * Le `PDFA_def.ps` livré, avec le chemin ABSOLU du profil ICC et un titre propre. Rend un fichier
     * temporaire.
     */
    private function definitionAdaptee(string $source): string
    {
        $def = (string) file_get_contents((string) $this->definition);
        $def = str_replace('/ICCProfile (srgb.icc)', '/ICCProfile (' . str_replace('\\', '/', (string) $this->profilIcc) . ')', $def);
        $titre = self::titreSur($source);
        $def = str_replace('/Title (Title)', '/Title (' . $titre . ')', $def);
        $fichier = sys_get_temp_dir() . '/gedv2-pdfa-def-' . bin2hex(random_bytes(6)) . '.ps';
        file_put_contents($fichier, $def);

        return $fichier;
    }

    /** Titre PDF/A sobre et sûr : ASCII seul (les DOCINFO PostScript ne sont pas de l'UTF-8). */
    private static function titreSur(string $source): string
    {
        $titre = 'Copie d archivage PDF/A de ' . pathinfo($source, PATHINFO_FILENAME);
        if (function_exists('iconv')) {
            $titre = (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $titre);
        }
        $titre = (string) preg_replace('/[^A-Za-z0-9 ._-]/', '_', $titre);

        return mb_substr($titre, 0, 120);
    }

    /**
     * Exécute Ghostscript et rend null en cas de succès, sinon la raison nommée. Ghostscript peut sortir
     * avec 0 tout en n'ayant rien produit (PDF chiffré) : les diagnostics sont donc lus, pas seulement le
     * code de sortie.
     */
    private function executer(string $entree, string $sortie, string $definition): ?string
    {
        $commande = [
            (string) $this->ghostscript,
            '-dPDFA=2', '-dBATCH', '-dNOPAUSE', '-dNOOUTERSAVE',
            '-sColorConversionStrategy=RGB', '-sDEVICE=pdfwrite',
            // Politique 2 : Ghostscript produit une copie CONFORME sur les pièces réelles. Mesuré le
            // 09.12 : politique 0 laisse manquer le XMP, politique 1 laisse les polices non embarquées.
            '-dPDFACompatibilityPolicy=2',
            // PDF/A n'admet pas la transparence telle quelle (SMask) : Ghostscript l'aplatit sur
            // demande. Sans ce drapeau, la facture scannée échouait sur XMP et polices.
            '-dHaveTransparency=false',
            '-sOutputFile=' . $sortie,
            '--permit-file-read=' . str_replace('\\', '/', (string) $this->profilIcc),
            '-f', $definition, $entree,
        ];
        // Sous délai : un PDF sur lequel Ghostscript boucle ne gèle plus l'ingestion (pack réel du 02-12).
        $r = ProcessusBorne::executer($commande, $this->delaiS);
        if ($r['code'] === -1 && !$r['interrompu'] && $r['sortie'] === 'démarrage impossible') {
            return self::MSG_DEMARRAGE;
        }
        if ($r['interrompu']) {
            return sprintf(self::MSG_DELAI, $this->delaiS);
        }
        $diagnostic = $r['sortie'];
        $code = $r['code'];

        if (preg_match('/requires a password/i', $diagnostic) === 1) {
            return self::MSG_CHIFFRE;
        }
        // Un fichier corrompu est une cause définitive, nommée comme telle : jamais relancé en boucle.
        if (preg_match('/Unrecoverable error|No pages will be processed|Couldn.t initialise file/i', $diagnostic) === 1) {
            return self::MSG_CORROMPU;
        }
        if ($code !== 0) {
            return 'conversion PDF/A refusée : ' . self::resume($diagnostic);
        }
        if (!is_file($sortie) || filesize($sortie) === 0) {
            return self::MSG_SORTIE;
        }

        return null;
    }

    /** Premier message d'erreur net de Ghostscript, borné : jamais une trace entière à l'écran. */
    private static function resume(string $diagnostic): string
    {
        foreach (preg_split('/\R/', $diagnostic) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '' || str_starts_with($ligne, 'GPL Ghostscript') || str_starts_with($ligne, 'Copyright')
                || str_starts_with($ligne, 'This software') || str_starts_with($ligne, 'Processing pages')) {
                continue;
            }
            if (preg_match('/error|Error|invalid|Invalid|cannot|Cannot|undefined/i', $ligne) === 1) {
                return mb_substr($ligne, 0, 200);
            }
        }

        return 'Ghostscript a refusé le fichier';
    }

    /**
     * Cherche un fichier livré par Ghostscript à côté du binaire (Windows : `<gs>/lib`, `<gs>/iccprofiles` ;
     * Linux : `/usr/share/ghostscript/<version>/…`), et accepte une surcharge explicite par `$candidats` ou
     * par variable d'environnement (`GS_ICC_SRGB`, `GS_PDFA_DEF`). Rend le premier chemin existant.
     *
     * @param list<string> $candidats
     */
    public static function trouver(array $candidats, string $nom): ?string
    {
        $env = getenv($nom === 'srgb.icc' ? 'GS_ICC_SRGB' : 'GS_PDFA_DEF');
        if (is_string($env) && $env !== '') {
            array_unshift($candidats, $env);
        }
        $gs = Outils::ghostscript();
        if ($gs !== null) {
            $racine = dirname(dirname($gs));                 // <gs>/bin/<binaire> → <gs>
            $candidats[] = $nom === 'srgb.icc' ? $racine . '/iccprofiles/' . $nom : $racine . '/lib/' . $nom;
        }
        // Dispositions Linux réelles : Debian range sous `<version>/lib`, Fedora range le fichier
        // directement dans `/usr/share/ghostscript/lib` (sans répertoire de version). Le second cas
        // manquait : la copie PDF/A échouait pourtant avec Ghostscript présent.
        $motifs = $nom === 'srgb.icc'
            ? ['/usr/share/ghostscript/*/iccprofiles/' . $nom,
                '/usr/share/ghostscript/iccprofiles/' . $nom,
                '/usr/share/color/icc/ghostscript/' . $nom]
            : ['/usr/share/ghostscript/*/lib/' . $nom,
                '/usr/share/ghostscript/lib/' . $nom,
                '/usr/share/doc/ghostscript/examples/' . $nom,
                '/usr/share/ghostscript/*/examples/' . $nom];
        foreach ($motifs as $motif) {
            foreach (glob($motif) ?: [] as $fichier) {
                $candidats[] = $fichier;
            }
        }
        foreach ($candidats as $candidat) {
            if ($candidat !== '' && is_file($candidat)) {
                return $candidat;
            }
        }

        return null;
    }
}
