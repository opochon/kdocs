//! Rolling : ce qu'on peut compacter sans perdre l'historique utile.
//!
//! Règle arrêtée : tous les enregistrements **manuels** restent. Des autos, on ne garde que la
//! **première et la dernière de chaque session** (une session = les autos entre deux enregistrements
//! manuels). Les autos intermédiaires partent en compaction au-delà du seuil.

use crate::version::{Nature, Version};

/// Seuil de compaction.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Politique {
    /// Nombre de versions au-delà duquel on compacte.
    pub max_versions: usize,
}

impl Default for Politique {
    fn default() -> Self {
        Self { max_versions: 60 }
    }
}

/// Numéros de version à retirer. Liste vide tant que le seuil n'est pas dépassé.
pub fn a_compacter(versions: &[Version], politique: &Politique) -> Vec<u32> {
    if versions.len() <= politique.max_versions {
        return Vec::new();
    }

    let mut a_retirer = Vec::new();
    let mut debut_session = 0usize;

    for (index, version) in versions.iter().enumerate() {
        if version.nature == Nature::Manuelle {
            ajouter_intermediaires(versions, debut_session, index, &mut a_retirer);
            debut_session = index + 1;
        }
    }
    ajouter_intermediaires(versions, debut_session, versions.len(), &mut a_retirer);

    a_retirer
}

/// Entre `debut` (inclus) et `fin` (exclu), retire les autos qui ne sont ni la première ni la
/// dernière de la session.
fn ajouter_intermediaires(versions: &[Version], debut: usize, fin: usize, sortie: &mut Vec<u32>) {
    if fin.saturating_sub(debut) > 2 {
        for version in &versions[debut + 1..fin - 1] {
            sortie.push(version.numero);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::empreinte::Empreinte;

    fn auto(numero: u32) -> Version {
        Version::nouvelle(
            numero,
            Empreinte::calculer(format!("auto {numero}").as_bytes()),
            Nature::Auto,
        )
    }

    fn manuelle(numero: u32) -> Version {
        Version::nouvelle(
            numero,
            Empreinte::calculer(format!("main {numero}").as_bytes()),
            Nature::Manuelle,
        )
    }

    const SEUIL_BAS: Politique = Politique { max_versions: 2 };

    #[test]
    fn sous_le_seuil_rien_n_est_compacted() {
        let versions = vec![auto(1), auto(2)];
        assert!(a_compacter(&versions, &SEUIL_BAS).is_empty());
    }

    #[test]
    fn garde_la_premiere_et_la_derniere_auto_de_la_session() {
        let versions = vec![auto(1), auto(2), auto(3), auto(4)];
        assert_eq!(a_compacter(&versions, &SEUIL_BAS), vec![2, 3]);
    }

    #[test]
    fn ne_touche_jamais_un_enregistrement_manuel() {
        let versions = vec![auto(1), manuelle(2), auto(3), auto(4), auto(5)];
        assert_eq!(a_compacter(&versions, &SEUIL_BAS), vec![4]);
    }

    #[test]
    fn deux_sessions_compactees_separement() {
        let versions = vec![
            auto(1),
            auto(2),
            auto(3),
            manuelle(4),
            auto(5),
            auto(6),
            auto(7),
        ];
        assert_eq!(a_compacter(&versions, &SEUIL_BAS), vec![2, 6]);
    }

    #[test]
    fn une_session_d_un_seul_auto_ne_donne_rien() {
        let versions = vec![auto(1), manuelle(2), auto(3)];
        assert!(a_compacter(&versions, &SEUIL_BAS).is_empty());
    }
}
