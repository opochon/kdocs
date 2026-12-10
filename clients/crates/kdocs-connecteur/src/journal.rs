//! Journal local lisible : une ligne datée par événement, jamais un secret.

use crate::erreur::ErreurCli;
use crate::horloge::{HorlogePartagee, horodatage};
use std::fs::OpenOptions;
use std::io::Write;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};

/// Gravité d'un événement, écrite en clair dans le journal.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Niveau {
    Info,
    Avertissement,
    Erreur,
}

impl Niveau {
    pub fn etiquette(self) -> &'static str {
        match self {
            Self::Info => "INFO",
            Self::Avertissement => "ATTENTION",
            Self::Erreur => "ERREUR",
        }
    }
}

/// Ce que le connecteur doit pouvoir raconter.
pub trait Journal: Send + Sync {
    fn noter(&self, niveau: Niveau, source: &str, message: &str);
}

/// Journal partagé par les composants d'une même session.
pub type JournalPartage = Arc<dyn Journal>;

/// Journal de fichier : `%LOCALAPPDATA%\K-Docs\Connecteur\journal.log`.
///
/// Chaque ligne est écrite et refermée aussitôt : un arrêt brutal du poste ne perd pas la dernière
/// ligne, et deux processus (installation et ouverture) peuvent écrire dans le même fichier.
pub struct JournalFichier {
    chemin: PathBuf,
    horloge: HorlogePartagee,
}

impl JournalFichier {
    pub fn nouveau(chemin: PathBuf, horloge: HorlogePartagee) -> Self {
        Self { chemin, horloge }
    }

    pub fn chemin(&self) -> &Path {
        &self.chemin
    }

    fn ecrire(&self, niveau: Niveau, source: &str, message: &str) {
        let ligne = format!(
            "{}  {:<9}  {:<16}  {}\n",
            horodatage(self.horloge.millis()),
            niveau.etiquette(),
            sur_une_ligne(source),
            sur_une_ligne(message)
        );
        if let Some(dossier) = self.chemin.parent()
            && !dossier.as_os_str().is_empty()
            && let Err(erreur) = std::fs::create_dir_all(dossier)
        {
            eprintln!(
                "journal indisponible ({} : {erreur}) : {ligne}",
                dossier.display()
            );
            return;
        }
        match OpenOptions::new()
            .create(true)
            .append(true)
            .open(&self.chemin)
        {
            Ok(mut fichier) => {
                if let Err(erreur) = fichier.write_all(ligne.as_bytes()) {
                    eprintln!("journal indisponible ({erreur}) : {ligne}");
                }
            }
            Err(erreur) => eprintln!(
                "journal indisponible ({} : {erreur}) : {ligne}",
                self.chemin.display()
            ),
        }
    }
}

impl Journal for JournalFichier {
    fn noter(&self, niveau: Niveau, source: &str, message: &str) {
        self.ecrire(niveau, source, message);
    }
}

/// Journal de banc : garde les lignes en mémoire pour que les tests puissent les vérifier.
#[doc(hidden)]
#[derive(Default)]
pub struct JournalMemoire {
    lignes: Mutex<Vec<String>>,
}

impl JournalMemoire {
    pub fn lignes(&self) -> Vec<String> {
        self.lignes
            .lock()
            .map(|lignes| lignes.clone())
            .unwrap_or_default()
    }

    pub fn contient(&self, fragment: &str) -> bool {
        self.lignes().iter().any(|ligne| ligne.contains(fragment))
    }
}

impl Journal for JournalMemoire {
    fn noter(&self, niveau: Niveau, source: &str, message: &str) {
        let ligne = format!("{} {source} : {message}", niveau.etiquette());
        if let Ok(mut lignes) = self.lignes.lock() {
            lignes.push(ligne);
        }
    }
}

/// Journal qui n'écrit rien : utilisé quand l'appelant a déjà un journal et ne veut pas de doublon.
#[derive(Default)]
pub struct JournalSilencieux;

impl Journal for JournalSilencieux {
    fn noter(&self, _niveau: Niveau, _source: &str, _message: &str) {}
}

/// Une entrée de journal tient sur une seule ligne : un message d'erreur Windows peut contenir des
/// retours à la ligne, et un journal illisible ne sert à personne.
fn sur_une_ligne(texte: &str) -> String {
    let propre: String = texte
        .chars()
        .map(|caractere| {
            if caractere == '\r' || caractere == '\n' || caractere == '\t' {
                ' '
            } else {
                caractere
            }
        })
        .collect();

    propre.split_whitespace().collect::<Vec<_>>().join(" ")
}

/// Ouvre le journal du poste, en créant son dossier au besoin.
pub fn journal_du_poste(chemin: &Path) -> Result<JournalPartage, ErreurCli> {
    if let Some(dossier) = chemin.parent() {
        std::fs::create_dir_all(dossier).map_err(|erreur| {
            ErreurCli::Configuration(format!(
                "le dossier du journal {} est inaccessible : {erreur}",
                dossier.display()
            ))
        })?;
    }
    let horloge: HorlogePartagee = Arc::new(crate::horloge::HorlogeSysteme);

    Ok(Arc::new(JournalFichier::nouveau(
        chemin.to_path_buf(),
        horloge,
    )))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::horloge::HorlogeSysteme;

    #[test]
    fn le_journal_n_a_qu_une_ligne_par_evenement() {
        assert_eq!(sur_une_ligne("a\r\nb\tc"), "a b c");
        assert_eq!(sur_une_ligne("  trop   d’espaces  "), "trop d’espaces");
    }

    #[test]
    fn le_journal_ecrit_des_lignes_datees_et_relisibles() {
        let dossier = std::env::temp_dir().join("kdocs-test-journal");
        let _ = std::fs::remove_dir_all(&dossier);
        let chemin = dossier.join("journal.log");
        let horloge: HorlogePartagee = Arc::new(HorlogeSysteme);
        let journal = JournalFichier::nouveau(chemin.clone(), horloge);

        journal.noter(Niveau::Info, "ouverture", "document 42 téléchargé");
        journal.noter(Niveau::Erreur, "envoi", "serveur\ninjoignable");

        let contenu = std::fs::read_to_string(&chemin).expect("journal lisible");
        let lignes: Vec<&str> = contenu.lines().collect();
        assert_eq!(lignes.len(), 2, "un événement = une ligne");
        assert!(lignes[0].contains("INFO"));
        assert!(lignes[0].contains("document 42 téléchargé"));
        assert!(lignes[1].contains("ERREUR"));
        assert!(lignes[1].contains("serveur injoignable"));

        let _ = std::fs::remove_dir_all(&dossier);
    }

    #[test]
    fn le_journal_de_banc_garde_les_lignes() {
        let journal = JournalMemoire::default();
        journal.noter(Niveau::Avertissement, "file", "zéro delta");
        assert!(journal.contient("zéro delta"));
        assert!(!journal.contient("absent"));
    }
}
