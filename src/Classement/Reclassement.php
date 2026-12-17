<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Socle\Fichiers;

/**
 * Règles du RECLASSEMENT d'une instance déjà peuplée : elles ne lisent pas de texte, elles décident
 * ce qu'on garde de l'existant. Un titre lisible et un émetteur crédible sont des choix déjà posés :
 * le reclassement ne les remplace pas par un repli générique. Un type lu mais absent de la nomenclature
 * est proposé à l'administrateur, jamais rabattu vers « Autre ».
 *
 * Toutes les décisions sont pures et testables ; `tools/classement/reclasser.php` les applique en
 * dry-run par défaut.
 */
final class Reclassement
{
    /**
     * Le titre retenu : l'existant s'il est utilisable et non générique ; sinon le titre lu, s'il est
     * utilisable ; sinon l'existant (on n'efface jamais un titre par une chaîne vide).
     */
    public static function titreRetenu(?string $existant, ?string $propose, ?string $nomFichier = null): string
    {
        $existant = trim((string) $existant);
        $propose = trim((string) $propose);

        $existantUtilisable = Regles::titreExistantUtilisable($existant, $nomFichier) && !Regles::titreGenerique($existant);
        if ($existantUtilisable) {
            return $existant;
        }
        // Un titre générique existant n'est remplacé que par un titre PLUS riche : le remplacer par
        // un autre repli générique ne ferait que du bruit dans le journal.
        if (Regles::titreUtilisable($propose, $nomFichier) && !Regles::titreGenerique($propose)) {
            return $propose;
        }
        if ($existant !== '' && Regles::titreExistantUtilisable($existant, $nomFichier)) {
            return $existant;
        }
        if (Regles::titreUtilisable($propose, $nomFichier)) {
            return $propose;
        }

        return $existant !== '' ? $existant : $propose;
    }

    /**
     * L'émetteur retenu : un existant crédible est conservé tel quel (raison sociale, forme juridique,
     * nom propre) ; seule une phrase peut être effacée. Sinon la proposition remplit le champ vide.
     */
    public static function emetteurRetenu(?string $existant, ?string $propose): ?string
    {
        $existant = trim((string) $existant);
        $propose = trim((string) $propose);
        if ($existant !== '' && Regles::emetteurCredible($existant)) {
            return $existant;
        }

        // L'existant est une phrase (verbe, service, pied de page) : le reclassement peut l'effacer.
        // Une PROPOSITION qui est elle-même une phrase n'entre pas non plus : sinon le reclassement
        // écrirait « Bien cordialement » à la place de rien. Mieux vaut un émetteur vide.
        return $propose !== '' && Regles::emetteurCredible($propose) ? $propose : null;
    }

    /**
     * Le montant retenu : une proposition absente n'EFFACE jamais un montant existant. Un
     * reclassement à blanc avait mis à NULL les montants lus à l'ingestion : c'est une donnée
     * utilisateur, elle ne se perd pas parce qu'une passe n'a rien retrouvé.
     */
    public static function montantRetenu(?float $existant, ?float $propose): ?float
    {
        return $propose ?? $existant;
    }

    /**
     * Date retenue : une date proposée crédible remplace l'existant ; sinon une date existante
     * crédible n'est jamais effacée par une passe qui n'a rien lu ; sinon aucune date.
     */
    public static function dateRetenue(?string $existant, ?string $propose): ?string
    {
        $propose = $propose === null ? null : trim($propose);
        if (Regles::datePlausible($propose)) {
            return $propose;
        }
        $existant = $existant === null ? null : trim($existant);
        if (Regles::datePlausible($existant)) {
            return $existant;
        }

        return null;
    }

    /** Préfixe de la raison posée par le classeur quand l'IA ne répondait pas. */
    public const RAISON_IA_INDISPONIBLE = 'IA indisponible';

    /** La raison stockée est-elle un reste de panne IA ? */
    public static function raisonIaPerimee(?string $stockee): bool
    {
        return str_starts_with(trim((string) $stockee), self::RAISON_IA_INDISPONIBLE);
    }

    /**
     * La raison à enregistrer. Une raison « IA indisponible » stockée est remplacée par la nouvelle
     * (null = aucune, le champ est alors vidé) UNIQUEMENT si l'IA a répondu à ce passage. Sans réponse
     * de l'IA, ou pour un classement validé par un humain, la raison stockée est conservée.
     * Sert aussi à décider si la raison compte comme un changement.
     */
    public static function raisonRetenue(?string $stockee, ?string $nouvelle, bool $iaARepondu, bool $validationHumaine = false): ?string
    {
        if ($validationHumaine || !$iaARepondu || !self::raisonIaPerimee($stockee)) {
            return $stockee;
        }
        $nouvelle = trim((string) $nouvelle);

        return $nouvelle === '' ? null : $nouvelle;
    }

    /**
     * Statut retenu : AUCUN document n'est `valide` sans date crédible, même si la proposition ou
     * l'ancien statut prétend le contraire. Un reclassement ne rétrograde pas une pièce déjà
     * validée dont la date reste crédible, sauf état comptable interne (grand livre).
     */
    public static function statutRetenu(
        string $statutExistant,
        bool $propositionValide,
        ?string $date,
        ?string $dateExistante = null,
        bool $etatInterne = false,
    ): string {
        if ($etatInterne || !Regles::datePlausible($date)) {
            return 'a_controler';
        }
        if ($propositionValide) {
            return 'valide';
        }
        if ($statutExistant === 'valide' && Regles::datePlausible($dateExistante)) {
            return 'valide';
        }

        return 'a_controler';
    }

    /**
     * L'émetteur d'un lot (plusieurs pièces issues du même fichier source) : le nom crédible le plus
     * fréquent parmi les pièces qui en portent un. Une pièce centrale d'un jugement n'a pas d'en-tête ;
     * la première page du même lot le porte, et le rangement reste ainsi année/type/émetteur.
     *
     * @param list<string|null> $candidats
     */
    public static function emetteurDeLot(array $candidats): ?string
    {
        $compte = [];
        $forme = [];
        foreach ($candidats as $candidat) {
            $candidat = trim((string) $candidat);
            if ($candidat === '' || !Regles::emetteurCredible($candidat)) {
                continue;
            }
            $cle = Regles::normaliser(Regles::canonicaliserEmetteur($candidat));
            if ($cle === '') {
                continue;
            }
            $compte[$cle] = ($compte[$cle] ?? 0) + 1;
            $forme[$cle] ??= $candidat;
        }
        if ($compte === []) {
            return null;
        }
        $meilleur = null;
        $meilleurCompte = 0;
        foreach ($compte as $cle => $n) {
            if ($n > $meilleurCompte) {
                $meilleur = $cle;
                $meilleurCompte = $n;
            }
        }

        return $forme[$meilleur];
    }

    /**
     * Les types lus qui manquent à la nomenclature : proposés au rapport, dans l'ordre de rencontre.
     * « Autre » et les valeurs vides ne sont jamais proposés.
     *
     * @param list<string|null> $typesLus
     * @param list<string>      $typesNomenclature
     * @return list<string>
     */
    public static function typesAAjouter(array $typesLus, array $typesNomenclature): array
    {
        $ajouter = [];
        foreach ($typesLus as $type) {
            $type = trim((string) $type);
            if ($type === '' || Regles::estAutre($type) || Regles::typeDansNomenclature($type, $typesNomenclature)) {
                continue;
            }
            $deja = false;
            foreach ($ajouter as $connu) {
                if (Regles::memeType($connu, $type)) {
                    $deja = true;
                    break;
                }
            }
            if (!$deja) {
                $ajouter[] = $type;
            }
        }

        return $ajouter;
    }

    /**
     * Le chemin de rangement prévu, avec la même règle que le dépôt : année, type, puis émetteur.
     * Une phrase ou une valeur vide ne crée jamais un dossier : la pièce attend sous
     * `Emetteur_a_identifier`. Sert à mesurer TOUTES les pièces d'un reclassement à blanc, y compris
     * celles dont les métadonnées ne changent pas.
     *
     * @param array<string, mixed> $meta
     */
    public static function cheminPrevu(array $meta, string $cheminActuel): string
    {
        $annee = isset($meta['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $meta['date']) === 1
            ? substr((string) $meta['date'], 0, 4) : 'Sans_date';
        $type = isset($meta['type']) && $meta['type'] !== ''
            ? Fichiers::assainirSegment((string) $meta['type']) : Fichiers::assainirSegment('A classer');
        $emetteur = isset($meta['emetteur']) && $meta['emetteur'] !== ''
            && Regles::emetteurPeutNommerDossier((string) $meta['emetteur'])
            ? Fichiers::assainirSegment((string) $meta['emetteur'])
            : 'Emetteur_a_identifier';

        return $annee . '/' . $type . '/' . $emetteur . '/' . basename($cheminActuel);
    }

    /** Le chemin prévu passe-t-il par le dossier neutre des pièces sans émetteur ? */
    public static function sousEmetteurAIdentifier(string $chemin): bool
    {
        return in_array('Emetteur_a_identifier', explode('/', str_replace('\\', '/', $chemin)), true);
    }
}
