//! Emplacement du cache local. Le cache est **toujours** chiffré : c'est une décision, pas une
//! option de configuration.

use std::path::{Path, PathBuf};

#[derive(Clone, PartialEq, Eq, Debug)]
pub struct Emplacement {
    racine: PathBuf,
}

impl Emplacement {
    pub fn nouveau(racine: impl Into<PathBuf>) -> Self {
        Self {
            racine: racine.into(),
        }
    }

    pub fn racine(&self) -> &Path {
        &self.racine
    }

    pub fn documents(&self) -> PathBuf {
        self.racine.join("documents")
    }

    pub fn cles(&self) -> PathBuf {
        self.racine.join("cles")
    }

    pub fn journal(&self) -> PathBuf {
        self.racine.join("journal")
    }

    /// Un cache en clair n'est pas une option : la révocation repose sur le chiffrement.
    pub fn est_chiffre(&self) -> bool {
        true
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn range_chaque_partie_sous_la_racine() {
        let cache = Emplacement::nouveau("C:\\K\\.cache");
        assert_eq!(cache.documents(), PathBuf::from("C:\\K\\.cache\\documents"));
        assert_eq!(cache.cles(), PathBuf::from("C:\\K\\.cache\\cles"));
        assert_eq!(cache.journal(), PathBuf::from("C:\\K\\.cache\\journal"));
    }

    #[test]
    fn le_cache_est_toujours_chiffre() {
        assert!(Emplacement::nouveau("C:\\K\\.cache").est_chiffre());
    }
}
