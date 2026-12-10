//! Plan de montage : le même code pour le dossier et pour la lettre.

use crate::point::{self, ErreurPoint, Point};

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Mode {
    Dossier,
    Lettre,
}

#[derive(Clone, PartialEq, Eq, Debug)]
pub struct Plan {
    pub point: Point,
    pub cache_chiffre: bool,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum ErreurPlan {
    Point(ErreurPoint),
    Mode,
}

pub fn depuis_texte(mode: &str) -> Option<Mode> {
    match mode {
        "dossier" => Some(Mode::Dossier),
        "lettre" => Some(Mode::Lettre),
        _ => None,
    }
}

/// Compose le point de montage et vérifie que le mode et le point sont cohérents.
pub fn plan(mode: Mode, cible: &str, lettre_systeme: Option<char>) -> Result<Plan, ErreurPlan> {
    let point = point::analyser_avec(cible, lettre_systeme).map_err(ErreurPlan::Point)?;
    let coherent = matches!(
        (mode, &point),
        (Mode::Dossier, Point::Dossier(_)) | (Mode::Lettre, Point::Lettre(_))
    );
    if !coherent {
        return Err(ErreurPlan::Mode);
    }
    Ok(Plan {
        point,
        cache_chiffre: true,
    })
}

impl Plan {
    pub fn resume(&self) -> String {
        match &self.point {
            Point::Lettre(lettre) => format!("monter la lettre {lettre}: (cache chiffré)"),
            Point::Dossier(chemin) => {
                format!("monter le dossier {} (cache chiffré)", chemin.display())
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::path::PathBuf;

    #[test]
    fn dossier_et_lettre_sont_coherents() {
        assert_eq!(
            plan(Mode::Dossier, "C:\\K", None),
            Ok(Plan {
                point: Point::Dossier(PathBuf::from("C:\\K")),
                cache_chiffre: true,
            })
        );
        assert_eq!(
            plan(Mode::Lettre, "M:", None),
            Ok(Plan {
                point: Point::Lettre('M'),
                cache_chiffre: true,
            })
        );
    }

    #[test]
    fn mode_et_point_incoherents_sont_refuses() {
        assert_eq!(plan(Mode::Dossier, "M:", None), Err(ErreurPlan::Mode));
        assert_eq!(plan(Mode::Lettre, "C:\\K", None), Err(ErreurPlan::Mode));
    }

    #[test]
    fn lettre_du_systeme_refusee() {
        assert_eq!(
            plan(Mode::Lettre, "C:", Some('C')),
            Err(ErreurPlan::Point(ErreurPoint::LettreSysteme))
        );
    }

    #[test]
    fn mode_inconnu_refuse() {
        assert_eq!(depuis_texte("reseau"), None);
        assert_eq!(depuis_texte("dossier"), Some(Mode::Dossier));
        assert_eq!(depuis_texte("lettre"), Some(Mode::Lettre));
    }
}
