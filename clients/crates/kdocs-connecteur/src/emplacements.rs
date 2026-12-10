//! Emplacements du connecteur sur le poste.
//!
//! Tout vit sous `%LOCALAPPDATA%\K-Docs` :
//! - `Connecteur\` : programme copié, jeton, file d'envoi, journal ;
//! - `Travail\<document>\` : document de travail en clair, purgé après envoi confirmé.
//!
//! Aucun document de l'utilisateur n'est jamais rangé ailleurs, et le dossier de travail est un
//! sous-dossier distinct : une désinstallation ne peut pas confondre les deux.

use crate::erreur::ErreurCli;
use std::path::{Path, PathBuf};

/// Nom du sous-dossier racine, sous `%LOCALAPPDATA%`.
pub const RACINE: &str = "K-Docs";
/// Nom du sous-dossier du programme.
pub const CONNECTEUR: &str = "Connecteur";
/// Nom du sous-dossier des documents ouverts.
pub const TRAVAIL: &str = "Travail";
/// Nom du binaire installé.
pub const NOM_PROGRAMME: &str = "kdocs-connecteur.exe";
/// Nom du fichier de configuration (serveur, poste, compte).
pub const NOM_CONFIGURATION: &str = "config.json";
/// Nom du jeton scellé par DPAPI.
pub const NOM_JETON: &str = "jeton.bin";
/// Nom du journal lisible.
pub const NOM_JOURNAL: &str = "journal.log";

/// Arborescence locale d'un poste.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Emplacements {
    kdocs: PathBuf,
}

impl Emplacements {
    /// Emplacements réels du poste, lus dans `%LOCALAPPDATA%`.
    pub fn par_defaut() -> Result<Self, ErreurCli> {
        let base = std::env::var_os("LOCALAPPDATA").ok_or_else(|| {
            ErreurCli::Configuration(
                "LOCALAPPDATA est absente : impossible de situer le dossier du connecteur"
                    .to_string(),
            )
        })?;
        let base = PathBuf::from(base);
        if base.as_os_str().is_empty() {
            return Err(ErreurCli::Configuration(
                "LOCALAPPDATA est vide : impossible de situer le dossier du connecteur".to_string(),
            ));
        }

        Ok(Self::depuis_racine(base.join(RACINE)))
    }

    /// Arborescence à partir d'un dossier `K-Docs` donné (banc de tests, poste déplacé).
    pub fn depuis_racine(kdocs: impl Into<PathBuf>) -> Self {
        Self {
            kdocs: kdocs.into(),
        }
    }

    /// `%LOCALAPPDATA%\K-Docs`.
    pub fn kdocs(&self) -> &Path {
        &self.kdocs
    }

    /// `%LOCALAPPDATA%\K-Docs\Connecteur`.
    pub fn connecteur(&self) -> PathBuf {
        self.kdocs.join(CONNECTEUR)
    }

    /// `%LOCALAPPDATA%\K-Docs\Travail`.
    pub fn travail(&self) -> PathBuf {
        self.kdocs.join(TRAVAIL)
    }

    /// Dossier de travail d'un document : `Travail\<id>`.
    pub fn dossier_travail(&self, document: u32) -> PathBuf {
        self.travail().join(document.to_string())
    }

    /// Binaire installé.
    pub fn programme(&self) -> PathBuf {
        self.connecteur().join(NOM_PROGRAMME)
    }

    /// Fichier de configuration.
    pub fn configuration(&self) -> PathBuf {
        self.connecteur().join(NOM_CONFIGURATION)
    }

    /// Jeton d'appareil scellé.
    pub fn jeton(&self) -> PathBuf {
        self.connecteur().join(NOM_JETON)
    }

    /// Journal lisible.
    pub fn journal(&self) -> PathBuf {
        self.connecteur().join(NOM_JOURNAL)
    }

    /// File d'envoi persistante.
    pub fn file(&self) -> PathBuf {
        self.connecteur().join("file")
    }

    /// Crée les dossiers du programme (jamais le dossier de travail : il naît à l'ouverture).
    pub fn assurer(&self) -> Result<(), ErreurCli> {
        let dossier = self.connecteur();
        std::fs::create_dir_all(&dossier).map_err(|erreur| {
            ErreurCli::Configuration(format!(
                "le dossier du connecteur {} est inaccessible : {erreur}",
                dossier.display()
            ))
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn l_arborescence_respecte_la_decision() {
        let emplacements =
            Emplacements::depuis_racine(PathBuf::from(r"C:\Users\exemple\AppData\Local\K-Docs"));
        assert_eq!(
            emplacements.connecteur(),
            PathBuf::from(r"C:\Users\exemple\AppData\Local\K-Docs\Connecteur")
        );
        assert_eq!(
            emplacements.journal(),
            PathBuf::from(r"C:\Users\exemple\AppData\Local\K-Docs\Connecteur\journal.log")
        );
        assert_eq!(
            emplacements.dossier_travail(42),
            PathBuf::from(r"C:\Users\exemple\AppData\Local\K-Docs\Travail\42")
        );
        assert_eq!(
            emplacements.file(),
            PathBuf::from(r"C:\Users\exemple\AppData\Local\K-Docs\Connecteur\file")
        );
    }
}
