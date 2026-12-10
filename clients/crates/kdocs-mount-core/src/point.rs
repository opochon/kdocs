//! Point de montage : une lettre (`M:\`) ou un dossier NTFS existant (`C:\K`).
//!
//! Deux refus volontaires : une racine de volume (cfapi et Dokan n'y montent pas proprement) et la
//! lettre du système.

use std::path::{Component, Path, PathBuf};

#[derive(Clone, PartialEq, Eq, Debug)]
pub enum Point {
    Lettre(char),
    Dossier(PathBuf),
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum ErreurPoint {
    /// Ce n'est ni `X:` ni un chemin absolu.
    Forme,
    /// La lettre demandée est celle du système.
    LettreSysteme,
    /// `C:\`, `\\serveur\partage` : une racine de volume.
    RacineDeVolume,
    /// Chemin relatif.
    CheminRelatif,
}

pub fn analyser(texte: &str) -> Result<Point, ErreurPoint> {
    analyser_avec(texte, None)
}

/// `lettre_interdite` porte la lettre du système (lue par le binaire, jamais devinée ici).
pub fn analyser_avec(texte: &str, lettre_interdite: Option<char>) -> Result<Point, ErreurPoint> {
    let texte = texte.trim();
    if texte.is_empty() {
        return Err(ErreurPoint::Forme);
    }

    if let Some(lettre) = lire_lettre(texte) {
        if lettre_interdite.is_some_and(|interdite| interdite.to_ascii_uppercase() == lettre) {
            return Err(ErreurPoint::LettreSysteme);
        }
        return Ok(Point::Lettre(lettre));
    }

    let chemin = PathBuf::from(texte);
    if !chemin.is_absolute() {
        return Err(ErreurPoint::CheminRelatif);
    }
    if est_racine(&chemin) {
        return Err(ErreurPoint::RacineDeVolume);
    }
    Ok(Point::Dossier(chemin))
}

/// `M:`, `M:\` ou `M:/` — une seule lettre suivie de deux-points, barre facultative.
fn lire_lettre(texte: &str) -> Option<char> {
    let mut caracteres = texte.chars();
    let lettre = caracteres.next()?;
    let reste: String = caracteres.collect();
    let forme_valide = matches!(reste.as_str(), ":" | ":\\" | ":/");
    if forme_valide && lettre.is_ascii_alphabetic() {
        Some(lettre.to_ascii_uppercase())
    } else {
        None
    }
}

/// Vrai pour `C:\`, `\` et `\\serveur\partage` : un volume, pas un dossier montable.
pub fn est_racine(chemin: &Path) -> bool {
    let composants: Vec<Component<'_>> = chemin.components().collect();
    matches!(
        composants.as_slice(),
        [Component::RootDir] | [Component::Prefix(_)] | [Component::Prefix(_), Component::RootDir]
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn accepte_une_lettre() {
        assert_eq!(analyser("M:\\"), Ok(Point::Lettre('M')));
        assert_eq!(analyser("m:"), Ok(Point::Lettre('M')));
        assert_eq!(analyser("M:/"), Ok(Point::Lettre('M')));
    }

    #[test]
    fn refuse_la_lettre_du_systeme() {
        assert_eq!(
            analyser_avec("C:", Some('c')),
            Err(ErreurPoint::LettreSysteme)
        );
        assert_eq!(
            analyser_avec("C:\\", Some('c')),
            Err(ErreurPoint::LettreSysteme)
        );
    }

    #[test]
    fn refuse_une_fausse_lettre() {
        assert_eq!(analyser("MM:"), Err(ErreurPoint::CheminRelatif));
        assert_eq!(analyser("1:"), Err(ErreurPoint::CheminRelatif));
    }

    #[test]
    fn accepte_un_dossier_absolu() {
        assert_eq!(
            analyser("C:\\K"),
            Ok(Point::Dossier(PathBuf::from("C:\\K")))
        );
    }

    #[test]
    fn refuse_une_racine_de_volume() {
        assert_eq!(
            analyser("\\\\serveur\\partage"),
            Err(ErreurPoint::RacineDeVolume)
        );
    }

    #[test]
    fn reconnait_une_racine_de_volume() {
        assert!(est_racine(Path::new("C:\\")));
        assert!(!est_racine(Path::new("C:\\K")));
    }

    #[test]
    fn refuse_un_chemin_relatif() {
        assert_eq!(analyser("K"), Err(ErreurPoint::CheminRelatif));
        assert_eq!(analyser("K\\sous"), Err(ErreurPoint::CheminRelatif));
    }

    #[test]
    fn refuse_le_vide() {
        assert_eq!(analyser("   "), Err(ErreurPoint::Forme));
    }
}
