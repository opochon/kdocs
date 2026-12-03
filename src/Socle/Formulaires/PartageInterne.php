<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;

/**
 * Partage INTERNE d'un document (écran fiche document) : créer un partage vers un compte ou un
 * groupe, ou révoquer un partage existant.
 *
 * Les règles sont déclarées ici, pas dans le contrôleur : action dans une liste fermée, type de
 * destinataire dans une liste fermée, identifiant positif, et EXISTENCE du destinataire ou du
 * partage quand le service fournit le vérificateur. Le droit de lecture du destinataire reste une
 * règle métier de `Collaboration` (refus nommé), pas une règle de forme.
 */
final class PartageInterne extends Formulaire
{
    public const ACTIONS = ['interne', 'revoquer'];
    public const CIBLES = ['compte', 'groupe'];

    public string $action = 'interne';

    public string $cible_type = '';

    public int $cible = 0;

    public int $partage = 0;

    /**
     * @param (callable(string, int): bool)|null $cibleExiste
     * @param (callable(int): bool)|null $partageExiste
     */
    public function __construct(
        private readonly mixed $cibleExiste = null,
        private readonly mixed $partageExiste = null,
    ) {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(
        array $corps,
        ?callable $cibleExiste = null,
        ?callable $partageExiste = null,
    ): self {
        $formulaire = new self($cibleExiste, $partageExiste);
        $formulaire->action = trim((string) ($corps['action'] ?? 'interne'));
        $formulaire->cible_type = trim((string) ($corps['cible_type'] ?? ''));
        $formulaire->cible = is_numeric($corps['cible'] ?? null) ? (int) $corps['cible'] : 0;
        $formulaire->partage = is_numeric($corps['partage'] ?? null) ? (int) $corps['partage'] : 0;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'action' => 'action',
            'cible_type' => 'type de destinataire',
            'cible' => 'destinataire',
            'partage' => 'partage',
        ];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [
            'action' => [new In(self::ACTIONS, skipOnEmpty: false)],
        ];

        if ($this->action === 'interne') {
            $regles['cible_type'] = [
                self::obligatoire('type de destinataire'),
                new In(self::CIBLES, skipOnEmpty: false, when: fn (): bool => trim($this->cible_type) !== ''),
            ];
            $regles['cible'] = [new Number(min: 1, skipOnEmpty: false)];
            if (is_callable($this->cibleExiste) && $this->cible > 0 && in_array($this->cible_type, self::CIBLES, true)) {
                $regles['cible'][] = Validation::existe(
                    fn (mixed $valeur): bool => (bool) ($this->cibleExiste)($this->cible_type, (int) $valeur),
                    'Le destinataire demandé n’existe pas.',
                );
            }
        } elseif ($this->action === 'revoquer') {
            $regles['partage'] = [new Number(min: 1, skipOnEmpty: false)];
            if (is_callable($this->partageExiste) && $this->partage > 0) {
                $regles['partage'][] = Validation::existe(
                    fn (mixed $valeur): bool => (bool) ($this->partageExiste)((int) $valeur),
                    'Le partage demandé n’existe pas.',
                );
            }
        }

        return $regles;
    }
}
