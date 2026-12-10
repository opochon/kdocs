//! Jeton d'appareil : scellé par DPAPI, portée utilisateur.
//!
//! Le jeton n'est jamais écrit en clair, jamais journalisé, jamais passé en argument. Le fichier
//! `jeton.bin` porte un en-tête de format puis le blob rendu par `CryptProtectData` : un blob DPAPI
//! n'est lisible que par le même utilisateur sur le même poste.

use crate::erreur::ErreurCli;
use std::path::{Path, PathBuf};

/// En-tête du fichier de jeton : permet de refuser un fichier étranger avant d'appeler DPAPI.
pub const EN_TETE: &[u8] = b"KDOCS-JETON-1\n";

/// Chiffrement local du jeton (DPAPI en production, banc en test).
pub trait Scelleur: Send + Sync {
    /// Scelle un clair en un blob opaque.
    fn sceller(&self, clair: &[u8]) -> Result<Vec<u8>, ErreurCli>;
    /// Rouvre un blob scellé. Un blob d'un autre utilisateur ou d'un autre poste est refusé.
    fn ouvrir(&self, scelle: &[u8]) -> Result<Vec<u8>, ErreurCli>;
}

/// Emplacement et format du jeton d'appareil.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CoffreJeton {
    chemin: PathBuf,
}

impl CoffreJeton {
    pub fn nouveau(chemin: impl Into<PathBuf>) -> Self {
        Self {
            chemin: chemin.into(),
        }
    }

    pub fn chemin(&self) -> &Path {
        &self.chemin
    }

    /// Écrit le jeton scellé. Le clair n'existe qu'en mémoire le temps de l'appel.
    pub fn enregistrer(&self, jeton: &str, scelleur: &dyn Scelleur) -> Result<(), ErreurCli> {
        if jeton.trim().is_empty() {
            return Err(ErreurCli::Jeton(
                "le serveur n’a rendu aucun jeton : le poste n’est pas appairé".to_string(),
            ));
        }
        let scelle = scelleur.sceller(jeton.as_bytes())?;
        if let Some(dossier) = self.chemin.parent() {
            std::fs::create_dir_all(dossier).map_err(|erreur| {
                ErreurCli::Jeton(format!(
                    "le dossier du jeton {} est inaccessible : {erreur}",
                    dossier.display()
                ))
            })?;
        }
        let mut contenu = Vec::with_capacity(EN_TETE.len() + scelle.len());
        contenu.extend_from_slice(EN_TETE);
        contenu.extend_from_slice(&scelle);
        std::fs::write(&self.chemin, &contenu).map_err(|erreur| {
            ErreurCli::Jeton(format!(
                "le jeton n’a pas pu être écrit dans {} : {erreur}",
                self.chemin.display()
            ))
        })
    }

    /// Relit le jeton, ou `None` si le poste n'est pas appairé.
    ///
    /// Un fichier présent mais illisible est une erreur nommée : continuer sans jeton ferait
    /// échouer chaque envoi sans que l'utilisateur sache pourquoi.
    pub fn lire(&self, scelleur: &dyn Scelleur) -> Result<Option<String>, ErreurCli> {
        let contenu = match std::fs::read(&self.chemin) {
            Ok(contenu) => contenu,
            Err(erreur) if erreur.kind() == std::io::ErrorKind::NotFound => return Ok(None),
            Err(erreur) => {
                return Err(ErreurCli::Jeton(format!(
                    "le jeton {} est illisible : {erreur}",
                    self.chemin.display()
                )));
            }
        };
        let scelle = contenu.strip_prefix(EN_TETE).ok_or_else(|| {
            ErreurCli::Jeton(format!(
                "{} n’est pas un jeton K-Docs : relancez l’installation",
                self.chemin.display()
            ))
        })?;
        let clair = scelleur.ouvrir(scelle)?;
        let jeton = String::from_utf8(clair).map_err(|_| {
            ErreurCli::Jeton("le jeton déchiffré n’est pas du texte UTF-8".to_string())
        })?;
        if jeton.trim().is_empty() {
            return Err(ErreurCli::Jeton(
                "le jeton déchiffré est vide : relancez l’installation".to_string(),
            ));
        }

        Ok(Some(jeton))
    }

    /// Retire le jeton (désinstallation). Absent = déjà fait, jamais une erreur.
    pub fn effacer(&self) -> Result<(), ErreurCli> {
        match std::fs::remove_file(&self.chemin) {
            Ok(()) => Ok(()),
            Err(erreur) if erreur.kind() == std::io::ErrorKind::NotFound => Ok(()),
            Err(erreur) => Err(ErreurCli::Jeton(format!(
                "le jeton {} n’a pas pu être retiré : {erreur}",
                self.chemin.display()
            ))),
        }
    }
}

/// Scelleur de banc : décalage d'octets, **tests uniquement**. Il ne remplace jamais DPAPI dans un
/// binaire livré : le vrai scelleur vient de `plateforme::scelleur`.
#[doc(hidden)]
pub struct ScelleurDeBanc {
    pub decalage: u8,
}

impl Scelleur for ScelleurDeBanc {
    fn sceller(&self, clair: &[u8]) -> Result<Vec<u8>, ErreurCli> {
        Ok(clair
            .iter()
            .map(|octet| octet.wrapping_add(self.decalage))
            .collect())
    }

    fn ouvrir(&self, scelle: &[u8]) -> Result<Vec<u8>, ErreurCli> {
        Ok(scelle
            .iter()
            .map(|octet| octet.wrapping_sub(self.decalage))
            .collect())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Un dossier distinct par test : les tests tournent en parallèle dans le même processus.
    fn coffre(nom: &str) -> (CoffreJeton, std::path::PathBuf) {
        let dossier = std::env::temp_dir().join(format!("kdocs-test-jeton-{nom}"));
        let _ = std::fs::remove_dir_all(&dossier);
        (CoffreJeton::nouveau(dossier.join("jeton.bin")), dossier)
    }

    #[test]
    fn aller_retour_du_jeton() {
        let (coffre, dossier) = coffre("aller-retour");
        let scelleur = ScelleurDeBanc { decalage: 0x2a };

        coffre
            .enregistrer("jeton-secret", &scelleur)
            .expect("écriture");
        let contenu = std::fs::read(coffre.chemin()).expect("fichier écrit");
        assert!(contenu.starts_with(EN_TETE));
        assert!(
            !contenu
                .windows(12)
                .any(|fenetre| fenetre == b"jeton-secret"),
            "le jeton ne doit jamais apparaître en clair dans le fichier"
        );
        assert_eq!(
            coffre.lire(&scelleur).expect("lecture"),
            Some("jeton-secret".to_string())
        );

        let _ = std::fs::remove_dir_all(&dossier);
    }

    #[test]
    fn un_poste_non_appaire_n_a_pas_de_jeton() {
        let (coffre, dossier) = coffre("non-appaire");
        assert_eq!(
            coffre
                .lire(&ScelleurDeBanc { decalage: 1 })
                .expect("lecture"),
            None
        );
        let _ = std::fs::remove_dir_all(&dossier);
    }

    #[test]
    fn un_fichier_etranger_est_refuse_nomme() {
        let (coffre, dossier) = coffre("etranger");
        std::fs::create_dir_all(coffre.chemin().parent().unwrap_or(&dossier)).expect("dossier");
        std::fs::write(coffre.chemin(), b"pas un jeton").expect("écriture");
        let erreur = coffre
            .lire(&ScelleurDeBanc { decalage: 1 })
            .expect_err("fichier étranger");
        assert!(matches!(erreur, ErreurCli::Jeton(_)));

        let _ = std::fs::remove_dir_all(&dossier);
    }

    #[test]
    fn un_jeton_vide_est_refuse_a_l_ecriture() {
        let (coffre, dossier) = coffre("vide");
        assert!(
            coffre
                .enregistrer("   ", &ScelleurDeBanc { decalage: 1 })
                .is_err()
        );
        let _ = std::fs::remove_dir_all(&dossier);
    }

    #[test]
    fn effacer_un_jeton_absent_n_est_pas_une_erreur() {
        let (coffre, dossier) = coffre("effacer");
        coffre.effacer().expect("idempotent");
        let _ = std::fs::remove_dir_all(&dossier);
    }
}
