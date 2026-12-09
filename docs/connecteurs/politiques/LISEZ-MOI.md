# Politique `AutoLaunchProtocolsFromOrigins`

Supprime la confirmation « Ouvrir K-Docs ? » quand le portail lance `kdocs://`. Elle ne remplace
pas l'enregistrement du protocole : `kdocs` reste déclaré par l'agent dans
`HKCU\Software\Classes\kdocs` (décision `docs/secteurs/edition-poste.md`).

## Valeur à pousser

Fichier : `autolaunch-kdocs.json` (le contenu complet est la valeur, une seule ligne de JSON).

```json
[
  { "allowed_origins": ["https://k-ged.exemple.ch"], "protocol": "kdocs" }
]
```

Remplacer `https://k-ged.exemple.ch` par l'adresse réelle de l'instance. Plusieurs instances : une
entrée par origine dans `allowed_origins`, ou une entrée par protocole.

## Où

| Navigateur | Clé | Valeur | Type |
|---|---|---|---|
| Edge | `HKLM\SOFTWARE\Policies\Microsoft\Edge` | `AutoLaunchProtocolsFromOrigins` | `REG_SZ` |
| Chrome | `HKLM\SOFTWARE\Policies\Google\Chrome` | `AutoLaunchProtocolsFromOrigins` | `REG_SZ` |

Déploiement par l'outil de parc (SYSTEM), puis rafraîchissement dynamique de la politique : pas de
réinstallation de l'agent.

## Règles de la politique (documentation Microsoft)

- Windows, Edge ≥ 85. Applicable en obligatoire ; rafraîchissement dynamique ; par profil.
- `protocol` : nom seul, en minuscules, **sans** `:`, `://` ni majuscules (`kdocs`, pas `kdocs:`).
- `allowed_origins` : motifs d'origine, sans `/path` ni `@query` ; une entrée qui en contient est
  ignorée.
- Si le protocole n'est pas listé, ou si l'origine ne correspond pas, la confirmation reste.

## Ce qu'on ne fait pas

Aucune extension navigateur : la politique suffit. La baseline de sécurité d'Edge recommande de
refuser les hôtes de messagerie native enregistrés en HKCU (`NativeMessagingUserLevelHosts`), et une
extension ajouterait une surface (validation de `sender.origin`, revue de distribution) pour un
service déjà rendu par `kdocs://`.

## Contrôle

1. Portail de test : clic sur « Ouvrir dans Word » → aucune boîte de dialogue.
2. Même lien depuis une autre origine → confirmation affichée (la politique est bien limitée).
3. `kdocs://` saisi à la main ou lien forgé (chemin, autre serveur, identifiant non numérique) →
   refusé par l'agent, indépendamment de la politique.
