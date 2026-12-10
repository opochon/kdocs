//! Noms de fichiers du dossier de travail.
//!
//! Règle du poste : un chemin complet reste sous 250 caractères (oracle de la décision
//! `decision-coffre-local.md`, point 7) pour que Word n'ait jamais un chemin trop long. Le nom
//! proposé par le serveur est donc nettoyé, jamais fait confiance :
//! - caractères interdits par Windows remplacés par `_` ;
//! - noms réservés (`CON`, `PRN`, `AUX`, `NUL`, `COM1`…, `LPT1`…) préfixés ;
//! - points et espaces de fin retirés (Windows les avale silencieusement) ;
//! - troncature en gardant l'extension, qui décide du type pour Office et pour le serveur.

use std::path::{Path, PathBuf};

/// Longueur maximale d'un chemin complet sous Windows, marge de sécurité comprise.
pub const CHEMIN_MAX: usize = 250;

/// Longueur maximale de l'extension conservée lors d'une troncature.
const EXTENSION_MAX: usize = 10;

/// Caractères interdits dans un nom de fichier Windows.
const INTERDITS: &[char] = &['<', '>', ':', '"', '/', '\\', '|', '?', '*'];

/// Noms réservés par Windows, quelle que soit l'extension.
const RESERVES: &[&str] = &[
    "CON", "PRN", "AUX", "NUL", "COM1", "COM2", "COM3", "COM4", "COM5", "COM6", "COM7", "COM8",
    "COM9", "LPT1", "LPT2", "LPT3", "LPT4", "LPT5", "LPT6", "LPT7", "LPT8", "LPT9",
];

/// Nom de fichier sûr pour un document, tenant dans le dossier de travail donné.
pub fn nom_de_fichier(nom_brut: &str, dossier: &Path) -> String {
    let base = nom_brut
        .rsplit(['/', '\\'])
        .next()
        .unwrap_or("document")
        .trim();

    let mut nom: String = base
        .chars()
        .map(|caractere| {
            if INTERDITS.contains(&caractere) || caractere.is_control() {
                '_'
            } else {
                caractere
            }
        })
        .collect();
    nom = nom.trim_end_matches(['.', ' ']).to_string();

    if nom.is_empty() || nom == "." || nom == ".." {
        nom = "document".to_string();
    }
    if est_reserve(&nom) {
        nom.insert(0, '_');
    }

    let disponible = budget(dossier);
    tronquer(&nom, disponible)
}

/// Chemin complet du document dans son dossier de travail.
pub fn chemin_de_travail(dossier: &Path, nom_serveur: &str) -> PathBuf {
    dossier.join(nom_de_fichier(nom_serveur, dossier))
}

/// Place disponible pour le nom, une fois le dossier et le séparateur comptés.
fn budget(dossier: &Path) -> usize {
    let dossier = dossier.to_string_lossy().chars().count();
    CHEMIN_MAX.saturating_sub(dossier + 1).max(1)
}

fn est_reserve(nom: &str) -> bool {
    let radical = nom.split('.').next().unwrap_or(nom).trim_end();
    RESERVES
        .iter()
        .any(|reserve| radical.eq_ignore_ascii_case(reserve))
}

/// Tronque le radical en gardant l'extension entière (jusqu'à 10 caractères).
fn tronquer(nom: &str, disponible: usize) -> String {
    if nom.chars().count() <= disponible {
        return nom.to_string();
    }

    let (radical, extension) = match nom.rsplit_once('.') {
        Some((radical, extension))
            if !radical.is_empty()
                && !extension.is_empty()
                && extension.chars().count() <= EXTENSION_MAX =>
        {
            (radical, Some(extension))
        }
        _ => (nom, None),
    };

    let suffixe = extension.map_or(0, |extension| extension.chars().count() + 1);
    let garde = disponible.saturating_sub(suffixe).max(1);
    let radical_tronque: String = radical.chars().take(garde).collect();
    let radical_tronque = radical_tronque.trim_end_matches(['.', ' ']);

    match extension {
        Some(extension) if !radical_tronque.is_empty() => {
            format!("{radical_tronque}.{extension}")
        }
        Some(extension) => format!("document.{extension}"),
        None => {
            if radical_tronque.is_empty() {
                "document".to_string()
            } else {
                radical_tronque.to_string()
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn dossier_profond(longueur: usize) -> PathBuf {
        PathBuf::from(format!("C:\\{}", "d".repeat(longueur)))
    }

    #[test]
    fn garde_un_nom_ordinaire() {
        let dossier = PathBuf::from(r"C:\Users\exemple\AppData\Local\K-Docs\Travail\42");
        assert_eq!(
            nom_de_fichier("Rapport 2026.docx", &dossier),
            "Rapport 2026.docx"
        );
    }

    #[test]
    fn retire_le_chemin_et_les_caracteres_interdits() {
        let dossier = PathBuf::from(r"C:\Travail\7");
        assert_eq!(
            nom_de_fichier(r"..\..\secret:*.docx", &dossier),
            "secret__.docx"
        );
        assert_eq!(nom_de_fichier("a/b\\c.txt", &dossier), "c.txt");
    }

    #[test]
    fn refuse_un_nom_reserve_par_windows() {
        let dossier = PathBuf::from(r"C:\Travail\7");
        assert_eq!(nom_de_fichier("CON.docx", &dossier), "_CON.docx");
        assert_eq!(nom_de_fichier("lpt1.txt", &dossier), "_lpt1.txt");
        assert_eq!(nom_de_fichier("NUL", &dossier), "_NUL");
    }

    #[test]
    fn retire_les_points_et_espaces_de_fin() {
        let dossier = PathBuf::from(r"C:\Travail\7");
        assert_eq!(nom_de_fichier("note.docx. . ", &dossier), "note.docx");
        assert_eq!(nom_de_fichier("   ", &dossier), "document");
    }

    #[test]
    fn tronque_en_gardant_l_extension() {
        let dossier = PathBuf::from(r"C:\Travail\7");
        let nom = format!("{}.docx", "a".repeat(400));
        let obtenu = nom_de_fichier(&nom, &dossier);
        assert!(obtenu.ends_with(".docx"), "extension perdue : {obtenu}");
        assert_eq!(obtenu.chars().count(), 237);
    }

    #[test]
    fn le_chemin_complet_ne_depasse_jamais_250_caracteres() {
        let dossier = dossier_profond(180);
        let nom = format!("{}.xlsx", "b".repeat(300));
        let chemin = chemin_de_travail(&dossier, &nom);
        let longueur = chemin.to_string_lossy().chars().count();
        assert!(longueur <= CHEMIN_MAX, "chemin de {longueur} caractères");
        assert!(chemin.to_string_lossy().ends_with(".xlsx"));
    }

    #[test]
    fn un_dossier_deja_trop_profond_garde_un_nom_utile() {
        let dossier = dossier_profond(300);
        let chemin = chemin_de_travail(&dossier, "contrat.pdf");
        let nom = chemin
            .file_name()
            .and_then(|nom| nom.to_str())
            .unwrap_or("");
        assert_eq!(
            nom, "c.pdf",
            "il reste au moins un caractère et l’extension"
        );
    }

    #[test]
    fn une_extension_trop_longue_est_traitee_comme_du_radical() {
        let dossier = PathBuf::from(r"C:\Travail\7");
        let nom = format!("document.{}", "x".repeat(20));
        assert_eq!(nom_de_fichier(&nom, &dossier), nom, "rien à tronquer ici");
    }
}
