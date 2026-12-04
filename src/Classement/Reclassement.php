<?php

declare(strict_types=1);

namespace Ged\Classement;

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
        // Aucune proposition ne le remplace par une valeur vide.
        return $propose !== '' ? $propose : null;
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
}
