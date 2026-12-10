//! Zéro delta : rien n'a changé, on n'écrit pas de version, on le note.
//!
//! La comparaison porte sur l'**empreinte de contenu** (`crate::contenu::EmpreinteContenu`) : pour un
//! docx ou un odt, elle ignore les métadonnées d'enregistrement que l'application réécrit à chaque
//! fois. Comparer le SHA-256 des octets créait une version pour un simple réenregistrement (test réel
//! du 10.12.2026, document 134).

use crate::contenu::EmpreinteContenu;

/// Ce qu'il faut faire d'un contenu candidat.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Decision {
    /// Contenu différent (ou première version) : créer la version.
    Creer,
    /// Contenu identique à la dernière version : ne rien créer, noter « zéro delta ».
    ZeroDelta,
}

/// Décide à partir de l'empreinte de contenu de la dernière version connue et de celle du candidat.
///
/// La règle est celle du dépôt : une version par contenu distinct, jamais de doublon. Un
/// enregistrement qui ne change rien ne crée pas de version — le journal note « zéro delta ».
pub fn decider(
    derniere_contenu: Option<&EmpreinteContenu>,
    candidate: &EmpreinteContenu,
) -> Decision {
    match derniere_contenu {
        Some(derniere) if derniere == candidate => Decision::ZeroDelta,
        _ => Decision::Creer,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn contenu(octets: &[u8]) -> EmpreinteContenu {
        EmpreinteContenu::calculer_octets(None, octets)
    }

    #[test]
    fn premiere_version_toujours_creee() {
        assert_eq!(decider(None, &contenu(b"a")), Decision::Creer);
    }

    #[test]
    fn contenu_identique_est_zero_delta() {
        let derniere = contenu(b"meme contenu");
        assert_eq!(
            decider(Some(&derniere), &contenu(b"meme contenu")),
            Decision::ZeroDelta
        );
    }

    #[test]
    fn contenu_different_cree_une_version() {
        let derniere = contenu(b"avant");
        assert_eq!(
            decider(Some(&derniere), &contenu(b"apres")),
            Decision::Creer
        );
    }
}
