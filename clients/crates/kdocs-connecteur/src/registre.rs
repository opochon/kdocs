//! Enregistrement du protocole `kdocs://` sous `HKCU\Software\Classes\kdocs`.
//!
//! Règle : aucune valeur ne vient d'une entrée utilisateur, le chemin est celui de l'exécutable
//! installé. C'est la clé de l'utilisateur courant, donc **aucun droit administrateur**.
//! Documentation Microsoft : « Registering an Application to a URI Scheme ».
//!
//! La commande est toujours `"<exe>" "%1"` : Windows transmet le lien en argument, le connecteur
//! l'analyse ensuite avec `kdocs_core::lien` (lien strict, jamais d'exécution).

use crate::erreur::ErreurCli;
use std::path::Path;

/// Clé du protocole.
pub const CLE_PROTOCOLE: &str = r"Software\Classes\kdocs";
/// Description lisible affichée par Windows.
pub const DESCRIPTION: &str = "URL:K-Docs Protocol";

/// Accès minimal au registre (implémenté par la plateforme, doublé en mémoire pour les tests).
pub trait Registre: Send + Sync {
    /// Écrit une valeur texte. `nom` vide = valeur par défaut de la clé.
    fn ecrire(&self, cle: &str, nom: &str, valeur: &str) -> Result<(), ErreurCli>;
    /// Supprime une clé et tout son contenu. Absente = déjà fait.
    fn supprimer(&self, cle: &str) -> Result<(), ErreurCli>;
}

/// Commande inscrite sous `shell\open\command`.
pub fn commande(exe: &Path) -> String {
    format!("\"{}\" \"%1\"", exe.display())
}

/// Inscrit le protocole pour l'utilisateur courant.
pub fn enregistrer(registre: &dyn Registre, exe: &Path) -> Result<(), ErreurCli> {
    if exe.as_os_str().is_empty() {
        return Err(ErreurCli::Registre(
            "chemin de l’exécutable vide : le protocole ne peut pas être inscrit".to_string(),
        ));
    }
    registre.ecrire(CLE_PROTOCOLE, "", DESCRIPTION)?;
    registre.ecrire(CLE_PROTOCOLE, "URL Protocol", "")?;
    registre.ecrire(
        &format!("{CLE_PROTOCOLE}\\shell\\open\\command"),
        "",
        &commande(exe),
    )
}

/// Retire le protocole. Absent = déjà fait.
pub fn retirer(registre: &dyn Registre) -> Result<(), ErreurCli> {
    registre.supprimer(CLE_PROTOCOLE)
}

/// Registre de banc : note les écritures et les suppressions pour les vérifier.
#[doc(hidden)]
#[derive(Default)]
pub struct RegistreDeBanc {
    ecritures: std::sync::Mutex<Vec<(String, String, String)>>,
    suppressions: std::sync::Mutex<Vec<String>>,
}

impl RegistreDeBanc {
    pub fn ecritures(&self) -> Vec<(String, String, String)> {
        self.ecritures
            .lock()
            .map(|valeurs| valeurs.clone())
            .unwrap_or_default()
    }

    pub fn suppressions(&self) -> Vec<String> {
        self.suppressions
            .lock()
            .map(|valeurs| valeurs.clone())
            .unwrap_or_default()
    }
}

impl Registre for RegistreDeBanc {
    fn ecrire(&self, cle: &str, nom: &str, valeur: &str) -> Result<(), ErreurCli> {
        if let Ok(mut ecritures) = self.ecritures.lock() {
            ecritures.push((cle.to_string(), nom.to_string(), valeur.to_string()));
        }

        Ok(())
    }

    fn supprimer(&self, cle: &str) -> Result<(), ErreurCli> {
        if let Ok(mut suppressions) = self.suppressions.lock() {
            suppressions.push(cle.to_string());
        }

        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::path::PathBuf;

    #[test]
    fn la_commande_guillemete_l_exe_et_le_lien() {
        let exe =
            PathBuf::from(r"C:\Users\exemple\AppData\Local\K-Docs\Connecteur\kdocs-connecteur.exe");
        assert_eq!(
            commande(&exe),
            r#""C:\Users\exemple\AppData\Local\K-Docs\Connecteur\kdocs-connecteur.exe" "%1""#
        );
    }

    #[test]
    fn l_enregistrement_pose_les_trois_valeurs_attendues() {
        let registre = RegistreDeBanc::default();
        enregistrer(&registre, &PathBuf::from(r"C:\K\kdocs-connecteur.exe")).expect("inscription");

        let ecritures = registre.ecritures();
        assert_eq!(ecritures.len(), 3);
        assert_eq!(
            ecritures[0],
            (
                CLE_PROTOCOLE.to_string(),
                String::new(),
                DESCRIPTION.to_string()
            )
        );
        assert_eq!(
            ecritures[1],
            (
                CLE_PROTOCOLE.to_string(),
                "URL Protocol".to_string(),
                String::new()
            )
        );
        assert_eq!(ecritures[2].0, r"Software\Classes\kdocs\shell\open\command");
        assert_eq!(ecritures[2].2, r#""C:\K\kdocs-connecteur.exe" "%1""#);
    }

    #[test]
    fn le_retrait_supprime_l_arbre_du_protocole() {
        let registre = RegistreDeBanc::default();
        retirer(&registre).expect("retrait");
        assert_eq!(registre.suppressions(), vec![CLE_PROTOCOLE.to_string()]);
    }

    #[test]
    fn un_chemin_vide_est_refuse() {
        let registre = RegistreDeBanc::default();
        assert!(enregistrer(&registre, Path::new("")).is_err());
        assert!(registre.ecritures().is_empty());
    }
}
