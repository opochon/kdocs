<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Workflows\Action;
use Ged\Workflows\Admin;
use Ged\Workflows\Declencheur;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Création d'un workflow (`POST /workflows/admin`) : le nom était déjà exigé par le service, mais les
 * types de déclencheur et d'action, le filtre, le champ visé, le destinataire du courriel et l'URL du
 * webhook étaient acceptés tels quels. Ils sont désormais des listes fermées / règles déclarées,
 * alignées sur le formulaire d'édition (`WorkflowNom`) et sur les constantes du moteur.
 *
 * La normalisation en définition Paperless reste dans `Ged\Workflows\Formulaire::workflow()` ; ce
 * formulaire ne fait que JUGER la saisie avant l'écriture.
 */
final class WorkflowCreation extends Formulaire
{
    #[Required]
    #[Length(max: 128)]
    public string $nom = '';

    #[Number(min: 0, skipOnEmpty: true)]
    public ?string $ordre = null;

    public int $declencheur_type = Declencheur::AJOUT;

    public string $declencheur_filtre = 'aucun';

    public int $action_type = Action::AFFECTATION;

    public string $action_champ = 'titre';

    #[Email(skipOnEmpty: true)]
    public string $courriel_to = '';

    public string $webhook_url = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->ordre = array_key_exists('ordre', $corps) ? trim((string) $corps['ordre']) : null;
        $formulaire->declencheur_type = is_numeric($corps['declencheur_type'] ?? null)
            ? (int) $corps['declencheur_type'] : Declencheur::AJOUT;
        $formulaire->declencheur_filtre = trim((string) ($corps['declencheur_filtre'] ?? 'aucun'));
        $formulaire->action_type = is_numeric($corps['action_type'] ?? null)
            ? (int) $corps['action_type'] : Action::AFFECTATION;
        $formulaire->action_champ = trim((string) ($corps['action_champ'] ?? 'titre'));
        $formulaire->courriel_to = trim((string) ($corps['courriel_to'] ?? ''));
        $formulaire->webhook_url = trim((string) ($corps['webhook_url'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'nom' => 'nom',
            'ordre' => 'ordre',
            'declencheur_type' => 'type de déclencheur',
            'declencheur_filtre' => 'filtre du déclencheur',
            'action_type' => 'type d’action',
            'action_champ' => 'champ de l’action',
            'courriel_to' => 'destinataire du courriel',
            'webhook_url' => 'URL du webhook',
        ];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [
            'declencheur_type' => [new In(array_keys(Declencheur::TYPES), skipOnEmpty: false)],
            'declencheur_filtre' => [new In(array_keys(Admin::FILTRES), skipOnEmpty: false)],
            'action_type' => [new In(array_keys(Action::TYPES), skipOnEmpty: false)],
        ];

        if (in_array($this->action_type, [Action::AFFECTATION, Action::RETRAIT], true)) {
            $regles['action_champ'] = [new In(array_keys(Admin::CHAMPS), skipOnEmpty: false)];
            if ($this->action_type === Action::RETRAIT && $this->action_champ === 'titre') {
                $regles['action_champ'][] = new Callback(
                    static fn (): Result => (new Result())->addErrorWithoutPostProcessing(
                        'Le titre ne se retire pas : choisissez « Affecter » ou un autre champ.',
                    ),
                    skipOnEmpty: false,
                );
            }
        }

        if ($this->action_type === Action::COURRIEL) {
            $regles['courriel_to'] = [self::obligatoire('destinataire du courriel')];
        }
        if ($this->action_type === Action::WEBHOOK) {
            $regles['webhook_url'] = [self::obligatoire('URL du webhook')];
        }

        return $regles;
    }
}
