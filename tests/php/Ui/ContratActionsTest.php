<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Securite\DroitsRoutes;
use PHPUnit\Framework\TestCase;

/**
 * Garde du CONTRAT D'ACTIONS (lot v5-actions-contrat), jouée par la porte PHPUnit.
 *
 * Le contrat `docs/maquette/ACTIONS.json` est dérivé de la mesure DOM versionnée
 * `docs/maquette/actions.mesure.json` (commande unique :
 * `node tools/ui/mesurer-actions.mjs`). Ce test échoue dès que les deux divergent :
 *   - une action mesurée absente du contrat ;
 *   - une action du contrat dont l'id, la méthode ou l'URL ne correspond plus ;
 *   - une action présente dans une seule UI dont l'état n'est pas « web seulement » /
 *     « mobile seulement » ;
 *   - une action « partagée » qui n'est plus servie par l'une des deux UI.
 *
 * Il ne remplace pas la mesure : il refuse qu'on élargisse le contrat ou qu'on torde la règle pour
 * faire passer une dérive. En cas d'échec, on corrige la mesure (donc le code/gabarit) ou le contrat,
 * jamais la règle.
 */
final class ContratActionsTest extends TestCase
{
    private const ETATS = ['partagee', 'web seulement', 'mobile seulement', 'absente'];

    /** @var array<string, mixed> */
    private array $contrat;

    /** @var array<string, mixed> */
    private array $mesure;

    protected function setUp(): void
    {
        $this->contrat = $this->charger('docs/maquette/ACTIONS.json');
        $this->mesure = $this->charger('docs/maquette/actions.mesure.json');
    }

    /** @return array<string, mixed> */
    private function charger(string $relatif): array
    {
        $chemin = dirname(__DIR__, 3) . '/' . $relatif;
        self::assertFileExists($chemin, "fichier du contrat d'actions absent : {$relatif}");
        $brut = file_get_contents($chemin);
        self::assertNotFalse($brut, "fichier illisible : {$relatif}");
        $donnees = json_decode($brut, true);
        self::assertIsArray($donnees, "JSON invalide : {$relatif}");

        return $donnees;
    }

    /**
     * Index des actions du contrat par identifiant stable.
     *
     * @return array<string, array<string, mixed>>
     */
    private function actionsDuContrat(): array
    {
        $actions = $this->contrat['actions'] ?? null;
        self::assertIsArray($actions, 'ACTIONS.json : la clé « actions » doit être une liste');
        $index = [];
        foreach ($actions as $action) {
            self::assertIsArray($action, 'ACTIONS.json : action mal formée');
            $id = (string) ($action['id'] ?? '');
            self::assertNotSame('', $id, 'ACTIONS.json : identifiant vide');
            self::assertArrayNotHasKey($id, $index, "ACTIONS.json : identifiant dupliqué {$id}");
            $index[$id] = $action;
        }

        return $index;
    }

    /**
     * Index des actions mesurées par identifiant stable, avec l'écran d'origine.
     *
     * @return array<string, array<string, mixed>>
     */
    private function actionsMesurees(): array
    {
        $ecrans = $this->mesure['ecrans'] ?? null;
        self::assertIsArray($ecrans, 'actions.mesure.json : la clé « ecrans » doit être une liste');
        $index = [];
        foreach ($ecrans as $ecran) {
            self::assertIsArray($ecran, 'actions.mesure.json : écran mal formé');
            $nom = (string) ($ecran['ecran'] ?? '');
            $actions = $ecran['actions'] ?? null;
            self::assertIsArray($actions, "actions.mesure.json : actions absentes pour {$nom}");
            foreach ($actions as $action) {
                self::assertIsArray($action, "actions.mesure.json : action mal formée pour {$nom}");
                $id = (string) ($action['id'] ?? '');
                self::assertNotSame('', $id, "actions.mesure.json : identifiant vide pour {$nom}");
                self::assertArrayNotHasKey($id, $index, "actions.mesure.json : identifiant dupliqué {$id}");
                $action['ecran'] = $nom;
                $index[$id] = $action;
            }
        }

        return $index;
    }

    /** État attendu d'après les deux présences mesurées (règle unique, sans exception). */
    private function etatAttendu(string $web, string $mobile): string
    {
        if ($web === 'oui' && $mobile === 'oui') {
            return 'partagee';
        }
        if ($web === 'oui') {
            return 'web seulement';
        }
        if ($mobile === 'oui') {
            return 'mobile seulement';
        }

        return 'absente';
    }

    public function testTouteActionMesureeEstDansLeContrat(): void
    {
        $contrat = $this->actionsDuContrat();
        $mesure = $this->actionsMesurees();
        $manquantes = [];
        foreach ($mesure as $id => $action) {
            if (!isset($contrat[$id])) {
                $manquantes[] = sprintf(
                    '%s :: %s :: %s',
                    (string) ($action['ecran'] ?? ''),
                    $id,
                    (string) ($action['cle'] ?? ''),
                );
            }
        }
        self::assertSame([], $manquantes,
            "Actions mesurées absentes du contrat :\n" . implode("\n", $manquantes));
    }

    public function testChaqueActionDuContratCorrespondALaMesure(): void
    {
        $contrat = $this->actionsDuContrat();
        $mesure = $this->actionsMesurees();
        $ecarts = [];
        foreach ($contrat as $id => $action) {
            $vue = $mesure[$id] ?? null;
            if ($vue === null) {
                $ecarts[] = sprintf('%s :: %s : action du contrat absente de la mesure (id changé ?)',
                    (string) ($action['ecran'] ?? ''), $id);
                continue;
            }
            foreach (['methode', 'url', 'web', 'mobile', 'etat'] as $champ) {
                $attendu = $vue[$champ] ?? null;
                $observe = $action[$champ] ?? null;
                if ($attendu !== $observe) {
                    $ecarts[] = sprintf(
                        '%s :: %s :: %s : attendu %s, vu %s',
                        (string) ($action['ecran'] ?? ''),
                        $id,
                        $champ,
                        json_encode($attendu, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        json_encode($observe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    );
                }
            }
        }
        self::assertSame([], $ecarts,
            "Actions du contrat qui ne correspondent plus à la mesure :\n" . implode("\n", $ecarts));
    }

    public function testLetatCorrespondAuxPresencesWebEtMobile(): void
    {
        $contrat = $this->actionsDuContrat();
        $ecarts = [];
        foreach ($contrat as $id => $action) {
            $web = (string) ($action['web'] ?? '');
            $mobile = (string) ($action['mobile'] ?? '');
            $etat = (string) ($action['etat'] ?? '');
            if (!in_array($web, ['oui', 'non'], true) || !in_array($mobile, ['oui', 'non'], true)) {
                $ecarts[] = "{$id} : web/mobile doivent valoir oui ou non (vu {$web} / {$mobile})";
                continue;
            }
            $attendu = $this->etatAttendu($web, $mobile);
            if ($etat !== $attendu) {
                $ecarts[] = sprintf('%s : etat attendu « %s », vu « %s » (web=%s, mobile=%s)',
                    $id, $attendu, $etat, $web, $mobile);
            }
            if (!in_array($etat, self::ETATS, true)) {
                $ecarts[] = "{$id} : etat inconnu « {$etat} »";
            }
        }
        self::assertSame([], $ecarts,
            "États incohérents avec les présences web/mobile :\n" . implode("\n", $ecarts));
    }

    public function testUneActionPartageeEstServieParLesDeuxUi(): void
    {
        $contrat = $this->actionsDuContrat();
        $ecarts = [];
        foreach ($contrat as $id => $action) {
            if (($action['etat'] ?? '') !== 'partagee') {
                continue;
            }
            if (($action['web'] ?? '') !== 'oui' || ($action['mobile'] ?? '') !== 'oui') {
                $ecarts[] = sprintf('%s : « partagée » mais web=%s, mobile=%s',
                    $id, (string) ($action['web'] ?? ''), (string) ($action['mobile'] ?? ''));
            }
        }
        self::assertSame([], $ecarts,
            "Actions partagées qui ne sont plus servies par les deux UI :\n" . implode("\n", $ecarts));
    }

    public function testLesIdentifiantsSontUniquesEtStables(): void
    {
        $contrat = $this->actionsDuContrat();
        $motif = '/^[a-z0-9]+(?:-[a-z0-9]+)*--[a-z0-9]+(?:-[a-z0-9]+)*$/';
        $invalides = [];
        foreach ($contrat as $id => $action) {
            if (preg_match($motif, $id) !== 1) {
                $invalides[] = "{$id} : identifiant non conforme au format écran--clé";
            }
            if (($action['ecran'] ?? '') === '') {
                $invalides[] = "{$id} : écran vide";
            }
        }
        self::assertSame([], $invalides,
            "Identifiants instables ou mal formés :\n" . implode("\n", $invalides));
    }

    public function testUnePermissionAbsenteEstMotivee(): void
    {
        $contrat = $this->actionsDuContrat();
        $motifsConnus = [
            'permission portee par le gabarit',
            'aucune garde dans la route',
            'non mesurable : destination hors application',
        ];
        $ecarts = [];
        foreach ($contrat as $id => $action) {
            $permission = $action['permission'] ?? null;
            $motif = $action['permission_motif'] ?? null;
            if ($permission !== null && $motif !== null) {
                $ecarts[] = "{$id} : permission connue mais motif présent";
            }
            if ($permission === null) {
                if (!is_string($motif) || $motif === '') {
                    $ecarts[] = "{$id} : permission absente sans motif";
                } elseif (!in_array($motif, $motifsConnus, true)) {
                    $ecarts[] = "{$id} : motif inconnu « {$motif} »";
                }
            }
        }
        self::assertSame([], $ecarts,
            "Permissions non déterminées sans motif clair :\n" . implode("\n", $ecarts));
    }

    /**
     * Chemin réellement soumis à la garde : mêmes substitutions que le générateur du contrat.
     * Un geste JS n'a pas de route propre ; un fragment ou une action absente non plus.
     */
    private function cheminInterrogeable(?string $url): ?string
    {
        $url = $url === null ? '' : trim($url);
        if ($url === '' || $url === '(action absente)') {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
            return null;
        }
        $chemin = strtok($url, '?');
        if ($chemin === false || $chemin === '') {
            return null;
        }
        $chemin = str_replace(['{n}', '{jeton}'], ['1', 'abc123'], $chemin);

        return str_starts_with($chemin, '/') ? $chemin : null;
    }

    private function permissionAttendue(string $methode, ?string $url, string $porte): ?string
    {
        if ($porte === 'geste') {
            return null;
        }
        $chemin = $this->cheminInterrogeable($url);

        return $chemin === null ? null : DroitsRoutes::permissionPour(strtoupper($methode), $chemin);
    }

    /**
     * La permission du contrat vient du registre réellement appliqué par la garde. Ce test la
     * recalcule : une route dont la permission change fait échouer la porte, même si la mesure et le
     * contrat n'ont pas encore été régénérés.
     */
    public function testLesPermissionsConnuesCorrespondentAuRegistre(): void
    {
        $contrat = $this->actionsDuContrat();
        $mesure = $this->actionsMesurees();
        $ecarts = [];
        foreach ($contrat as $id => $action) {
            $vue = $mesure[$id] ?? null;
            if ($vue === null) {
                continue; // déjà signalé par testChaqueActionDuContratCorrespondALaMesure
            }
            $attendu = $this->permissionAttendue(
                (string) ($vue['methode'] ?? 'GET'),
                isset($vue['url']) && is_string($vue['url']) ? $vue['url'] : null,
                (string) ($vue['porte'] ?? 'geste'),
            );
            $observe = $action['permission'] ?? null;
            if ($attendu !== $observe) {
                $ecarts[] = sprintf(
                    '%s :: %s :: permission : attendu %s, vu %s',
                    (string) ($action['ecran'] ?? ''),
                    $id,
                    json_encode($attendu, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    json_encode($observe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                );
            }
        }
        self::assertSame([], $ecarts,
            "Permissions du contrat qui ne correspondent plus au registre des routes :\n"
            . implode("\n", $ecarts));
    }
}
