//! Montage en lettre : `kdocs-disque M:`.

use kdocs_mount_core::plan::{self, ErreurPlan};

pub fn executer(arguments: &[String], lettre_systeme: Option<char>) -> Result<String, ErreurPlan> {
    match arguments {
        [lettre] => {
            plan::plan(plan::Mode::Lettre, lettre, lettre_systeme).map(|plan| plan.resume())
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
    fn monte_une_lettre() {
        assert_eq!(
            executer(&args(&["M:"]), Some('C')),
            Ok("monter la lettre M: (cache chiffré)".to_string())
        );
    }

    #[test]
    fn refuse_la_lettre_du_systeme() {
        assert_eq!(
            executer(&args(&["C:"]), Some('C')),
            Err(ErreurPlan::Point(
                kdocs_mount_core::point::ErreurPoint::LettreSysteme
            ))
        );
    }

    #[test]
    fn refuse_un_dossier_en_mode_lettre() {
        assert_eq!(
            executer(&args(&["C:\\K"]), Some('C')),
            Err(ErreurPlan::Mode)
        );
    }

    #[test]
    fn refuse_les_arguments_manquants() {
        assert_eq!(executer(&[], None), Err(ErreurPlan::Mode));
    }
}
