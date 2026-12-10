//! Révocation du cache : la commande « révoquer » doit toujours faire la même chose.

/// État du cache local d'un poste.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum EtatCache {
    Actif,
    Revoque,
}

/// Ce que le service doit exécuter pour une révocation.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct PlanRevocation {
    pub demonter: bool,
    pub supprimer_cache: bool,
    pub detruire_cle: bool,
}

impl PlanRevocation {
    /// Les trois gestes, dans cet ordre : démonter, supprimer, détruire la clé (crypto-effacement).
    pub fn complet() -> Self {
        Self {
            demonter: true,
            supprimer_cache: true,
            detruire_cle: true,
        }
    }
}

/// Applique une révocation. Idempotente : une seconde commande ne fait rien.
pub fn revoquer(etat: EtatCache) -> (EtatCache, Option<PlanRevocation>) {
    match etat {
        EtatCache::Actif => (EtatCache::Revoque, Some(PlanRevocation::complet())),
        EtatCache::Revoque => (EtatCache::Revoque, None),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn revocation_active_demande_les_trois_gestes() {
        let (etat, plan) = revoquer(EtatCache::Actif);
        assert_eq!(etat, EtatCache::Revoque);
        let plan = plan.expect("un plan est attendu");
        assert!(plan.demonter);
        assert!(plan.supprimer_cache);
        assert!(plan.detruire_cle);
    }

    #[test]
    fn revocation_idempotente() {
        let (etat, plan) = revoquer(EtatCache::Revoque);
        assert_eq!(etat, EtatCache::Revoque);
        assert!(plan.is_none());
    }
}
