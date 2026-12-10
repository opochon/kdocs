//! Montage en dossier : `kdocs-montage dossier C:\K`.

use kdocs_mount_core::plan::{self, ErreurPlan};

pub fn executer(arguments: &[String], lettre_systeme: Option<char>) -> Result<String, ErreurPlan> {
    match arguments {
        [mode, cible] => {
            let mode = plan::depuis_texte(mode).ok_or(ErreurPlan::Mode)?;
            plan::plan(mode, cible, lettre_systeme).map(|plan| plan.resume())
        }
        _ => Err(ErreurPlan::Mode),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(valeurs: &[&str]) -> Vec<String> {
        valeurs.iter().map(|valeur| (*valeur).to_string()).collect()
    }

    #[test]
    fn monte_un_dossier() {
        assert_eq!(
            executer(&args(&["dossier", "C:\\K"]), None),
            Ok("monter le dossier C:\\K (cache chiffré)".to_string())
        );
    }

    #[test]
    fn refuse_une_lettre_en_mode_dossier() {
        assert_eq!(
            executer(&args(&["dossier", "M:"]), None),
            Err(ErreurPlan::Mode)
        );
    }

    #[test]
    fn refuse_un_mode_inconnu() {
        assert_eq!(
            executer(&args(&["reseau", "C:\\K"]), None),
            Err(ErreurPlan::Mode)
        );
    }

    #[test]
    fn refuse_les_arguments_manquants() {
        assert_eq!(executer(&args(&["dossier"]), None), Err(ErreurPlan::Mode));
        assert_eq!(executer(&[], None), Err(ErreurPlan::Mode));
    }
}
