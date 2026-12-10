//! Zéro delta : rien n'a changé, on n'écrit pas de version, on le note.

use crate::empreinte::Empreinte;
use crate::version::Version;

/// Ce qu'il faut faire d'un contenu candidat.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Decision {
    /// Contenu différent (ou première version) : créer la version.
    Creer,
    /// Contenu identique à la dernière version : ne rien créer, noter « zéro delta ».
    ZeroDelta,
}

/// Décide à partir de la dernière version connue et de l'empreinte candidate.
///
/// La règle est celle du dépôt : une version par contenu distinct, jamais de doublon. Un
/// enregistrement qui ne change rien ne crée pas de version — le journal note « zéro delta ».
pub fn decider(derniere: Option<&Version>, candidate: &Empreinte) -> Decision {
    match derniere {
        Some(version) if version.empreinte == *candidate => Decision::ZeroDelta,
        _ => Decision::Creer,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::version::Nature;

    fn version(contenu: &[u8]) -> Version {
        Version::nouvelle(1, Empreinte::calculer(contenu), Nature::Manuelle)
    }

    #[test]
    fn premiere_version_toujours_creee() {
        assert_eq!(decider(None, &Empreinte::calculer(b"a")), Decision::Creer);
    }

    #[test]
    fn contenu_identique_est_zero_delta() {
        let derniere = version(b"meme contenu");
        assert_eq!(
            decider(Some(&derniere), &Empreinte::calculer(b"meme contenu")),
            Decision::ZeroDelta
        );
    }

    #[test]
    fn contenu_different_cree_une_version() {
        let derniere = version(b"avant");
        assert_eq!(
            decider(Some(&derniere), &Empreinte::calculer(b"apres")),
            Decision::Creer
        );
    }
}
