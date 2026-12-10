//! Connecteur : lien avec l'app en ligne, ouverture, versions, purge.
//!
//! Ce binaire ne contient aucune règle métier propre : il compose `kdocs-core`.

use kdocs_core::{lien, purge};

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum ErreurCli {
    Lien(lien::ErreurLien),
    Purge(purge::Motif),
    Usage,
}

pub fn plan_ouverture(lien_texte: &str) -> Result<String, ErreurCli> {
    let ouverture = lien::analyser(lien_texte).map_err(ErreurCli::Lien)?;
    Ok(format!("ouvrir le document {}", ouverture.document))
}

pub fn plan_purge(office_ferme: bool, envoi_confirme: bool) -> Result<String, ErreurCli> {
    purge::peut_purger(office_ferme, envoi_confirme).map_err(ErreurCli::Purge)?;
    Ok("purger le document de travail".to_string())
}

/// `kdocs-connecteur kdocs://ouvrir/12`
/// `kdocs-connecteur purge ferme confirme`
pub fn executer(arguments: &[String]) -> Result<String, ErreurCli> {
    match arguments {
        [lien_texte] if lien_texte.starts_with(lien::SCHEMA) => plan_ouverture(lien_texte),
        [commande, etat_office, etat_envoi] if commande == "purge" => {
            plan_purge(etat_office == "ferme", etat_envoi == "confirme")
        }
        _ => Err(ErreurCli::Usage),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(valeurs: &[&str]) -> Vec<String> {
        valeurs.iter().map(|valeur| (*valeur).to_string()).collect()
    }

    #[test]
    fn ouvre_un_lien_valide() {
        assert_eq!(
            executer(&args(&["kdocs://ouvrir/42"])),
            Ok("ouvrir le document 42".to_string())
        );
    }

    #[test]
    fn refuse_un_lien_forge() {
        assert_eq!(
            executer(&args(&["kdocs://ouvrir/42/x"])),
            Err(ErreurCli::Lien(lien::ErreurLien::Identifiant))
        );
    }

    #[test]
    fn purge_selon_les_deux_conditions() {
        assert_eq!(
            executer(&args(&["purge", "ferme", "confirme"])),
            Ok("purger le document de travail".to_string())
        );
        assert_eq!(
            executer(&args(&["purge", "ouvert", "confirme"])),
            Err(ErreurCli::Purge(purge::Motif::EnCours))
        );
        assert_eq!(
            executer(&args(&["purge", "ferme", "attente"])),
            Err(ErreurCli::Purge(purge::Motif::EnvoiNonConfirme))
        );
    }

    #[test]
    fn sans_argument_c_est_une_erreur_d_usage() {
        assert_eq!(executer(&[]), Err(ErreurCli::Usage));
        assert_eq!(executer(&args(&["ouvrir"])), Err(ErreurCli::Usage));
    }
}
