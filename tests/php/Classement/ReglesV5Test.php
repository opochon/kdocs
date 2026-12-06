<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use PHPUnit\Framework\TestCase;

/**
 * Oracles du lot v5-classement : lecture du type sur les mises en page réelles (relevé au pluriel,
 * confirmation de commande, décision juridique) et émetteur rapproché de l'ANNUAIRE des émetteurs
 * déjà validés. Aucune donnée réelle, aucun nom du banc : les noms ci-dessous sont fictifs.
 */
final class ReglesV5Test extends TestCase
{
    public function testUneConfirmationDeCommandeNEstPasUnCourrier(): void
    {
        $texte = "Boutique Modele\n"
            . "Confirmation de commande n° CMD-2026-0042\n"
            . "Merci pour votre commande.\n"
            . "Livraison prévue le 12.02.2026.\n";

        $type = Regles::typeEtPreuve($texte)['type'] ?? null;

        self::assertSame('Confirmation de commande', $type,
            'la nature d’envoi ne doit plus masquer une confirmation de commande');
    }

    public function testUnReleveDeComptesAuPlurielEstLuMemeDansUneLigneLarge(): void
    {
        $texte = "CREDIT REGIONAL FICTIF RELEVE DE COMPTES EN EUROS N° 005 Date d'arrêté : 31 Mai 2026\n"
            . "Votre agence\n"
            . "Modeleville\n";

        $type = Regles::typeEtPreuve($texte)['type'] ?? null;

        self::assertSame('Relevé', $type);
    }

    public function testUneDecisionSeReconnaitAuxTermesJudiciairesSansLeMotDecision(): void
    {
        $texte = "TRIBUNAL REGIONAL FICTIF\n"
            . "CONSIDÉRANT :\n"
            . "1. Le requérant a déposé une requête le 6 avril 2023.\n"
            . "2. A l'audience du 8 juin 2023, les parties ont conclu.\n"
            . "Le dispositif et les voies de droit sont réservés.\n";

        $type = Regles::typeEtPreuve($texte)['type'] ?? null;

        self::assertSame('Décision', $type);
    }

    public function testUnEmetteurConnuEstReconnuDansLEnteteAvantUneAgence(): void
    {
        $texte = "CREDIT REGIONAL FICTIF\n"
            . "Votre agence\n"
            . "Modeleville\n"
            . "18 Rue de l'Exemple\n"
            . "1200 Modeleville\n"
            . "RELEVE DE COMPTES EN EUROS N° 005\n";

        $lu = Regles::lireEmetteur($texte, '', [], ['credit regional fictif', 'autre emetteur connu']);

        self::assertSame('CREDIT REGIONAL FICTIF', $lu);
    }

    public function testUnEmetteurConnuEnPrefixeRendLeNomCompletDeLAnnuaire(): void
    {
        $texte = "Banque Fictive\n"
            . "Compte privé sociétaire\n"
            . "Date : 17.01.2026\n";

        $lu = Regles::lireEmetteur($texte, '', [], ['banque fictive des montagnes modele']);

        self::assertNotNull($lu);
        self::assertSame('banque fictive des montagnes modele', Regles::normaliser($lu),
            'un préfixe distinctif suffit à rapprocher l’émetteur de l’annuaire');
    }

    public function testLeBlocDestinataireNEstJamaisLEmetteurDeLAnnuaire(): void
    {
        $texte = "ETUDE FICTIVE MODELE\n"
            . "Avocats & notaires\n"
            . "Manon Exemple\n"
            . "Avocate au barreau\n"
            . "Courrier A\n"
            . "A l'att. de M. le Juge\n"
            . "TRIBUNAL REGIONAL FICTIF\n"
            . "Rue de l'Exemple 63\n"
            . "1200 Modeleville\n";

        $lu = Regles::lireEmetteur($texte, '', [], ['tribunal regional fictif']);

        self::assertNotSame('tribunal regional fictif', Regles::normaliser($lu),
            'le destinataire connu ne doit pas devenir l’émetteur');
    }

    public function testUneFormeJuridiqueLueEstConservee(): void
    {
        $texte = "Bank Fictive AG\n"
            . "Postfach 2565\n"
            . "4002 Bale\n"
            . "www.banque-fictive.invalid\n";

        self::assertSame('Bank Fictive AG', Regles::lireEmetteur($texte),
            'AG ne doit pas être réécrit en SA dans la proposition');
    }

    /**
     * Une pièce dont l'en-tête ne porte qu'un site web (aucune adresse, aucune forme juridique) :
     * le domaine de l'URL rapproché de la forme affichée donne l'émetteur, comme pour un courriel.
     */
    public function testUneUrlSeuleRapprocheeDeLaFormeAfficheeDonneLEmetteur(): void
    {
        $texte = "Bricolux Modele\n"
            . "https://www.bricolux-modele.invalid/contact\n"
            . "Facture n° 12\n";

        self::assertSame('Bricolux Modele', Regles::lireEmetteur($texte));
    }

    public function testLeCourrielPrendLExpediteurEtJamaisLeDestinataire(): void
    {
        $texte = "Courriel — De : commande@boutique-fictive.invalid — À : boite@autre-fictif.net\n"
            . "Date : 2026-05-01T15:48:12Z — Objet : votre commande\n"
            . "Merci ! Votre commande est validée.\n";

        $lu = Regles::lireEmetteur($texte, '', [], ['boutique fictive', 'autre fictif']);

        self::assertNotNull($lu);
        self::assertSame('boutique fictive', Regles::normaliser($lu));
    }

    /**
     * Aucun nom d'émetteur ni nom de fichier du banc ne doit être écrit en dur dans le classeur :
     * le banc mesure une capacité générale, pas un apprentissage par cœur. Le test lit la référence
     * hors dépôt quand elle est disponible et ne publie jamais un libellé.
     */
    public function testAucunNomDuBancNEstEcritDansLeClasseur(): void
    {
        $reference = getenv('GED_REFERENCE_CLASSEMENT') ?: (getenv('HOME') ?: '') . '/banc-paperless/reference.json';
        if (!is_file($reference)) {
            self::markTestSkipped('banc hors dépôt absent sur ce poste');
        }
        $brut = (string) file_get_contents($reference);
        if (str_starts_with($brut, "\xEF\xBB\xBF")) {
            $brut = substr($brut, 3);
        }
        $entrees = json_decode($brut, true);
        self::assertIsArray($entrees);
        $noms = [];
        foreach ($entrees as $entree) {
            if (!is_array($entree)) {
                continue;
            }
            foreach (['emetteur', 'titre'] as $champ) {
                $valeur = trim((string) ($entree[$champ] ?? ''));
                if (mb_strlen($valeur) >= 6) {
                    $noms[] = Regles::normaliser($valeur);
                }
            }
            $fichier = trim((string) ($entree['fichier'] ?? ''));
            if ($fichier !== '') {
                $noms[] = strtolower($fichier);
            }
        }
        $noms = array_values(array_unique(array_filter($noms)));
        self::assertNotSame([], $noms, 'référence du banc illisible');

        $racine = dirname(__DIR__, 3) . '/src/Classement';
        $sources = '';
        foreach (glob($racine . '/*.php') ?: [] as $fichier) {
            $sources .= "\n" . (string) file_get_contents($fichier);
        }
        $sourceNormalisee = Regles::normaliser($sources);
        $fuites = 0;
        foreach ($noms as $nom) {
            // Un libellé de référence est interdit ; les mots génériques d'un titre ne le sont pas.
            if (mb_strlen($nom) >= 12 && str_contains(' ' . $sourceNormalisee . ' ', ' ' . $nom . ' ')) {
                $fuites++;
            }
        }

        self::assertSame(0, $fuites, 'le classeur ne doit contenir aucun libellé du banc');
    }
}
