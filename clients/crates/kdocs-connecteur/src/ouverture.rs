//! Session d'ouverture : télécharger, ouvrir dans Office, surveiller, envoyer, purger.
//!
//! Une session = un document. Elle ne détruit jamais le travail de l'utilisateur :
//! - le document est écrit **en clair** dans `Travail\<id>` (décision du 09.12) ;
//! - chaque enregistrement part en version avec sa version de base ; un conflit devient une
//!   version parallèle côté serveur, jamais un écrasement ;
//! - un contenu identique à la version connue ne crée rien (« zéro delta ») ;
//! - hors ligne, la file garde tout et reprend au retour ;
//! - la purge n'a lieu qu'après **fermeture d'Office** *et* **confirmation du serveur**
//!   (`kdocs_core::purge::peut_purger`, règle du socle).

use crate::emplacements::Emplacements;
use crate::erreur::ErreurCli;
use crate::file_envoi::{GestionnaireFileEnvoi, MiseEnFile};
use crate::horloge::HorlogePartagee;
use crate::journal::{JournalPartage, Niveau};
use crate::noms;
use crate::serveur::{ClientEdition, EtatDocument, Geste};
use kdocs_core::purge;
use serde::{Deserialize, Serialize};
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::time::Duration;

/// Nom du fichier d'état posé à côté du document de travail.
pub const NOM_ETAT: &str = ".kdocs-etat.json";

/// Cadence d'observation du document (l'utilisateur n'attend jamais : c'est une lecture d'état).
pub const CADENCE: Duration = Duration::from_secs(2);

/// État local d'un document ouvert : il identifie le fichier comme nôtre avant toute purge.
#[derive(Clone, Debug, Serialize, Deserialize, PartialEq, Eq)]
pub struct EtatLocal {
    pub document: u32,
    pub nom: String,
    pub empreinte: String,
    pub version: u32,
    pub ouvert_le_ms: u64,
}

/// Résultat d'une observation.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Controle {
    /// Rien n'a changé, le document est toujours tenu par Office.
    EnCours,
    /// Un enregistrement a été vu (mis en file, peut-être déjà livré).
    Enregistre,
    /// Contenu identique à la version connue : aucune version, compté comme « zéro delta ».
    ZeroDelta,
    /// Le document de travail a disparu (supprimé à la main) : plus rien à purger.
    Disparu,
    /// Office a fermé le document.
    Ferme,
}

/// Bilan de fin de session.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Bilan {
    pub purge: bool,
    pub envois_en_attente: usize,
}

/// Ce que la session ne doit pas refaire à chaque tour : la dernière signature observée.
struct Observation {
    longueur: u64,
    date: Option<std::time::SystemTime>,
    empreinte: String,
}

/// Cadence du signal qui prolonge l'ouverture côté serveur (bail de `Edition\Ouvertures` : 10 min).
pub const SIGNAL_S: u64 = 300;

/// Session ouverte pour un document.
pub struct Session {
    document: u32,
    nom: String,
    chemin: PathBuf,
    dossier: PathBuf,
    client: Arc<dyn ClientEdition>,
    file: GestionnaireFileEnvoi,
    journal: JournalPartage,
    horloge: HorlogePartagee,
    /// Dernière empreinte connue du serveur (ou dernière livrée).
    derniere_empreinte: String,
    /// Dernière version confirmée par le serveur.
    version: u32,
    /// Dernière signature observée du fichier de travail.
    observation: Option<Observation>,
    /// Vrai dès qu'Office n'est plus détecté comme tenant le document.
    ferme: bool,
    /// Instant du dernier signal d'ouverture envoyé (le bail serveur dure 10 minutes).
    dernier_signal_ms: u64,
}

impl Session {
    /// Prépare la session : dossier de travail, téléchargement, état local, signal d'ouverture.
    pub fn ouvrir(
        emplacements: &Emplacements,
        document: u32,
        client: Arc<dyn ClientEdition>,
        file: GestionnaireFileEnvoi,
        journal: JournalPartage,
        horloge: HorlogePartagee,
    ) -> Result<Self, ErreurCli> {
        let etat: EtatDocument = client
            .document(document)
            .map_err(|erreur| ErreurCli::Serveur(erreur.to_string()))?;
        if etat.document != 0 && etat.document != document {
            return Err(ErreurCli::Serveur(format!(
                "le serveur a rendu le document {} au lieu de {document}",
                etat.document
            )));
        }

        let dossier = emplacements.dossier_travail(document);
        std::fs::create_dir_all(&dossier).map_err(|erreur| {
            ErreurCli::Fichier(format!(
                "le dossier de travail {} est inaccessible : {erreur}",
                dossier.display()
            ))
        })?;
        let nom = noms::nom_de_fichier(&etat.nom, &dossier);
        let chemin = dossier.join(&nom);

        journal.noter(
            Niveau::Info,
            "ouverture",
            &format!(
                "document {document} « {nom} » : dernière version v{}, téléchargement dans {}",
                etat.version,
                dossier.display()
            ),
        );
        let telechargement = client
            .telecharger(document, &chemin)
            .map_err(|erreur| ErreurCli::Serveur(erreur.to_string()))?;

        let etat_local = EtatLocal {
            document,
            nom: nom.clone(),
            empreinte: telechargement.empreinte.clone(),
            version: telechargement.version,
            ouvert_le_ms: horloge.millis(),
        };
        ecrire_etat(&dossier, &etat_local)?;

        if let Err(erreur) = client.signaler(document, Geste::Ouverture) {
            // Le signal est informatif (la fiche montre qui édite) : son échec ne bloque pas
            // l'ouverture, mais il est nommé dans le journal.
            journal.noter(
                Niveau::Avertissement,
                "ouverture",
                &format!("signal d’ouverture non enregistré : {erreur}"),
            );
        }

        Ok(Self {
            document,
            nom,
            chemin,
            dossier,
            client,
            file,
            journal,
            horloge,
            derniere_empreinte: telechargement.empreinte,
            version: telechargement.version,
            observation: None,
            ferme: false,
            dernier_signal_ms: etat_local.ouvert_le_ms,
        })
    }

    pub fn chemin(&self) -> &Path {
        &self.chemin
    }

    pub fn dossier(&self) -> &Path {
        &self.dossier
    }

    pub fn version(&self) -> u32 {
        self.version
    }

    pub fn est_ferme(&self) -> bool {
        self.ferme
    }

    /// Ouvre le document avec l'application associée (ShellExecute, verbe `open`).
    pub fn lancer_application(&self) -> Result<(), ErreurCli> {
        crate::plateforme::ouvrir(&self.chemin)
    }

    /// Observe le document : enregistrement, zéro delta, fermeture.
    ///
    /// `tenu` dit si une application tient encore le fichier ; c'est le seul signal de fermeture
    /// retenu (le fichier témoin `~$` ou le verrou d'écriture, selon la plateforme).
    pub fn controler(&mut self, tenu: bool) -> Result<Controle, ErreurCli> {
        if !self.chemin.is_file() {
            self.ferme = true;
            self.journal.noter(
                Niveau::Avertissement,
                "ouverture",
                &format!("document de travail {} disparu", self.chemin.display()),
            );
            return Ok(Controle::Disparu);
        }

        let signature = signature(&self.chemin);
        let inchange = match (&self.observation, &signature) {
            (Some(observation), Some((longueur, date))) => {
                observation.longueur == *longueur && observation.date == *date
            }
            _ => false,
        };
        if inchange {
            if !tenu {
                self.ferme = true;
                return Ok(Controle::Ferme);
            }
            return Ok(Controle::EnCours);
        }

        // Le fichier a bougé : on attend qu'il soit stable avant de le lire.
        let empreinte = match kdocs_core::empreinte::Empreinte::calculer_fichier(&self.chemin) {
            Ok(empreinte) => empreinte,
            Err(erreur) => {
                self.journal.noter(
                    Niveau::Avertissement,
                    "ouverture",
                    &format!("document de travail illisible : {erreur}"),
                );
                return Ok(Controle::EnCours);
            }
        };
        self.observation = signature.map(|(longueur, date)| Observation {
            longueur,
            date,
            empreinte: empreinte.as_str().to_string(),
        });

        if empreinte.as_str() == self.derniere_empreinte {
            self.journal.noter(
                Niveau::Info,
                "ouverture",
                &format!(
                    "document {} : zéro delta (même empreinte que la version v{})",
                    self.document, self.version
                ),
            );
            if !tenu {
                self.ferme = true;
            }
            return Ok(Controle::ZeroDelta);
        }

        self.enregistrer(empreinte.as_str())?;
        if !tenu {
            self.ferme = true;
        }

        Ok(Controle::Enregistre)
    }

    /// Met l'enregistrement courant en file et tente l'envoi tout de suite.
    fn enregistrer(&mut self, empreinte: &str) -> Result<(), ErreurCli> {
        let mise = self.file.mettre_en_file(
            self.document,
            &self.chemin,
            &self.nom,
            self.version,
            Some(&self.derniere_empreinte),
        )?;
        match mise {
            MiseEnFile::ZeroDelta => {
                self.derniere_empreinte = empreinte.to_string();
                return Ok(());
            }
            MiseEnFile::JamaisStable => return Ok(()),
            MiseEnFile::MiseEnFile(_) => {}
        }

        for resultat in self.file.traiter() {
            // La file est commune à tous les documents du poste : seul CE document met à jour
            // sa version et son empreinte connues.
            if resultat.livre && resultat.document == self.document {
                self.version = resultat.version;
                self.derniere_empreinte = empreinte.to_string();
            }
            if let Some(message) = &resultat.message
                && (resultat.conflit || !resultat.livre)
            {
                self.journal.noter(
                    if resultat.livre {
                        Niveau::Avertissement
                    } else {
                        Niveau::Erreur
                    },
                    "envoi",
                    message,
                );
            }
        }

        Ok(())
    }

    /// Tente de vider la file de ce document (une passe).
    pub fn vider_file(&mut self) {
        for resultat in self.file.traiter() {
            if resultat.document != self.document || !resultat.livre {
                continue;
            }
            self.version = resultat.version;
            self.derniere_empreinte = self
                .observation
                .as_ref()
                .map(|observation| observation.empreinte.clone())
                .unwrap_or_else(|| self.derniere_empreinte.clone());
        }
    }

    /// Fin de session : envoie ce qui peut l'être, purge si — et seulement si — c'est permis.
    ///
    /// `self.ferme` n'est vrai qu'après une observation où Office ne tenait plus le document :
    /// appeler `terminer()` trop tôt ne purge rien, il le dit dans le journal.
    pub fn terminer(&mut self) -> Result<Bilan, ErreurCli> {
        // Dernière chance d'envoyer ce qui est en file (réseau revenu entre-temps).
        self.vider_file();
        let en_attente = self.file.compter_pour(self.document);

        let empreinte_locale =
            kdocs_core::empreinte::Empreinte::calculer_fichier(&self.chemin).ok();
        let confirme = en_attente == 0
            && empreinte_locale
                .as_ref()
                .is_some_and(|empreinte| empreinte.as_str() == self.derniere_empreinte);

        let decision = purge::peut_purger(self.ferme, confirme);
        let mut purge_faite = false;
        match decision {
            Ok(()) => {
                retirer_document(&self.chemin, &self.journal);
                let etat = self.dossier.join(NOM_ETAT);
                if let Err(erreur) = std::fs::remove_file(&etat)
                    && erreur.kind() != std::io::ErrorKind::NotFound
                {
                    self.journal.noter(
                        Niveau::Avertissement,
                        "purge",
                        &format!(
                            "l’état local {} n’a pas pu être retiré : {erreur}",
                            etat.display()
                        ),
                    );
                }
                purge_faite = true;
                self.journal.noter(
                    Niveau::Info,
                    "purge",
                    &format!(
                        "document {} purgé après fermeture et confirmation (v{})",
                        self.document, self.version
                    ),
                );
            }
            Err(motif) => {
                let raison = if motif == purge::Motif::EnvoiNonConfirme {
                    format!(
                        "{en_attente} envoi(s) en attente : le document de travail est CONSERVÉ dans {}",
                        self.dossier.display()
                    )
                } else {
                    "Office tient encore le document : purge reportée".to_string()
                };
                self.journal.noter(Niveau::Avertissement, "purge", &raison);
            }
        }

        if let Err(erreur) = self.client.signaler(self.document, Geste::Fermeture) {
            self.journal.noter(
                Niveau::Avertissement,
                "ouverture",
                &format!("signal de fermeture non enregistré : {erreur}"),
            );
        }

        Ok(Bilan {
            purge: purge_faite,
            envois_en_attente: en_attente,
        })
    }

    /// Boucle de veille : bloque jusqu'à la fermeture d'Office.
    pub fn veiller(&mut self) -> Result<Option<Bilan>, ErreurCli> {
        // Une seule lecture au départ : le document vient d'être téléchargé.
        self.observation = signature(&self.chemin).map(|(longueur, date)| Observation {
            longueur,
            date,
            empreinte: self.derniere_empreinte.clone(),
        });
        loop {
            let tenu = crate::plateforme::fichier_tenu(&self.chemin);
            let controle = self.controler(tenu)?;
            match controle {
                Controle::Disparu | Controle::Ferme => return Ok(Some(self.terminer()?)),
                Controle::EnCours | Controle::Enregistre | Controle::ZeroDelta => {}
            }
            self.prolonger_ouverture();
            self.purger_orphelins();
            std::thread::sleep(CADENCE);
        }
    }

    /// Repousse le bail d'ouverture côté serveur (10 minutes) toutes les 5 minutes.
    ///
    /// Sans ce battement, la fiche cesserait d'afficher « en cours d'édition » au bout de dix
    /// minutes alors que l'utilisateur travaille encore. Un échec est nommé, jamais bloquant.
    fn prolonger_ouverture(&mut self) {
        let maintenant = self.horloge.millis();
        if maintenant.saturating_sub(self.dernier_signal_ms) < SIGNAL_S * 1_000 {
            return;
        }
        self.dernier_signal_ms = maintenant;
        if let Err(erreur) = self.client.signaler(self.document, Geste::Signal) {
            self.journal.noter(
                Niveau::Avertissement,
                "ouverture",
                &format!("signal de maintien non enregistré : {erreur}"),
            );
        }
    }

    /// Purge les anciens dossiers de travail laissés par un arrêt brutal, sans jamais toucher à
    /// un document encore ouvert ni à un envoi en attente.
    fn purger_orphelins(&self) {
        let travail = match self.dossier.parent() {
            Some(travail) => travail,
            None => return,
        };
        let lecture = match std::fs::read_dir(travail) {
            Ok(lecture) => lecture,
            Err(_) => return,
        };
        for entree in lecture.flatten() {
            let dossier = entree.path();
            if dossier == self.dossier || !dossier.is_dir() {
                continue;
            }
            let etat = match std::fs::read_to_string(dossier.join(NOM_ETAT)) {
                Ok(contenu) => contenu,
                Err(_) => continue,
            };
            let Ok(etat) = serde_json::from_str::<EtatLocal>(&etat) else {
                continue;
            };
            let chemin = dossier.join(noms::nom_de_fichier(&etat.nom, &dossier));
            if !chemin.is_file() || crate::plateforme::fichier_tenu(&chemin) {
                continue;
            }
            if self.file.en_attente_pour(etat.document) {
                continue;
            }
            self.journal.noter(
                Niveau::Info,
                "purge",
                &format!(
                    "session précédente du document {} : document de travail purgé",
                    etat.document
                ),
            );
            retirer_document(&chemin, &self.journal);
            let _ = std::fs::remove_file(dossier.join(NOM_ETAT));
        }
    }
}

/// Retire le document de travail et son état. Le dossier reste : il peut porter la trace de
/// l'ouverture, et un dossier vide ne gêne personne.
fn retirer_document(chemin: &Path, journal: &JournalPartage) {
    match std::fs::remove_file(chemin) {
        Ok(()) => {}
        Err(erreur) if erreur.kind() == std::io::ErrorKind::NotFound => {}
        Err(erreur) => journal.noter(
            Niveau::Erreur,
            "purge",
            &format!(
                "le document de travail {} n’a pas pu être purgé : {erreur}",
                chemin.display()
            ),
        ),
    }
}

fn ecrire_etat(dossier: &Path, etat: &EtatLocal) -> Result<(), ErreurCli> {
    let chemin = dossier.join(NOM_ETAT);
    let contenu = serde_json::to_vec_pretty(etat)
        .map_err(|erreur| ErreurCli::Fichier(format!("état local non sérialisable : {erreur}")))?;
    std::fs::write(&chemin, contenu)
        .map_err(|erreur| ErreurCli::Fichier(format!("{} : {erreur}", chemin.display())))
}

fn signature(chemin: &Path) -> Option<(u64, Option<std::time::SystemTime>)> {
    std::fs::metadata(chemin)
        .ok()
        .map(|meta| (meta.len(), meta.modified().ok()))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::file_envoi::GestionnaireFileEnvoi;
    use crate::journal::JournalMemoire;
    use crate::serveur::{Appairage, Depot, ErreurServeur, Telechargement};
    use std::sync::Mutex;

    struct ClientDeBanc {
        etat: EtatDocument,
        contenu: Vec<u8>,
        version_rendue: Mutex<u32>,
        depots: Mutex<Vec<(u32, String, u32)>>,
        gestes: Mutex<Vec<Geste>>,
        echecs: Mutex<u32>,
    }

    impl ClientDeBanc {
        fn nouveau(contenu: &[u8]) -> Arc<Self> {
            Arc::new(Self {
                etat: EtatDocument {
                    document: 42,
                    nom: "Rapport annuel.docx".to_string(),
                    mime: "application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                        .to_string(),
                    taille: contenu.len() as u64,
                    empreinte: kdocs_core::empreinte::Empreinte::calculer(contenu)
                        .as_str()
                        .to_string(),
                    version: 1,
                },
                contenu: contenu.to_vec(),
                version_rendue: Mutex::new(1),
                depots: Mutex::new(Vec::new()),
                gestes: Mutex::new(Vec::new()),
                echecs: Mutex::new(0),
            })
        }

        fn depots(&self) -> Vec<(u32, String, u32)> {
            self.depots
                .lock()
                .map(|depots| depots.clone())
                .unwrap_or_default()
        }

        fn gestes(&self) -> Vec<Geste> {
            self.gestes
                .lock()
                .map(|gestes| gestes.clone())
                .unwrap_or_default()
        }
    }

    impl ClientEdition for ClientDeBanc {
        fn appairer(
            &self,
            _code: &str,
            _verification: &str,
            _poste: &str,
        ) -> Result<Appairage, ErreurServeur> {
            Err(ErreurServeur::nouveau(None, "non utilisé"))
        }

        fn document(&self, document: u32) -> Result<EtatDocument, ErreurServeur> {
            if document != self.etat.document {
                return Err(ErreurServeur::nouveau(Some(404), "introuvable"));
            }
            Ok(self.etat.clone())
        }

        fn telecharger(
            &self,
            _document: u32,
            destination: &Path,
        ) -> Result<Telechargement, ErreurServeur> {
            std::fs::write(destination, &self.contenu)
                .map_err(|erreur| ErreurServeur::nouveau(None, erreur.to_string()))?;
            Ok(Telechargement {
                empreinte: self.etat.empreinte.clone(),
                version: self.etat.version,
                octets: self.contenu.len() as u64,
            })
        }

        fn deposer_version(
            &self,
            document: u32,
            instantane: &Path,
            nom_fichier: &str,
            version_base: u32,
            _commentaire: &str,
        ) -> Result<Depot, ErreurServeur> {
            if let Ok(mut echecs) = self.echecs.lock()
                && *echecs > 0
            {
                *echecs -= 1;
                return Err(ErreurServeur::nouveau(None, "réseau coupé"));
            }
            let contenu = std::fs::read(instantane)
                .map_err(|erreur| ErreurServeur::nouveau(None, erreur.to_string()))?;
            let empreinte = kdocs_core::empreinte::Empreinte::calculer(&contenu)
                .as_str()
                .to_string();
            let mut version = self.version_rendue.lock().map(|v| *v).unwrap_or(1);
            version += 1;
            if let Ok(mut rendue) = self.version_rendue.lock() {
                *rendue = version;
            }
            if let Ok(mut depots) = self.depots.lock() {
                depots.push((document, nom_fichier.to_string(), version_base));
            }
            Ok(Depot {
                version,
                empreinte,
                conflit: version_base != self.etat.version,
                version_base,
                version_avant: self.etat.version,
                deja: false,
            })
        }

        fn signaler(&self, _document: u32, geste: Geste) -> Result<(), ErreurServeur> {
            if let Ok(mut gestes) = self.gestes.lock() {
                gestes.push(geste);
            }
            Ok(())
        }
    }

    struct Banc {
        racine: PathBuf,
        emplacements: Emplacements,
        journal: Arc<JournalMemoire>,
        horloge: Arc<HorlogeDeBanc>,
        client: Arc<ClientDeBanc>,
    }

    /// Horloge de banc : avance à la demande (rejouer cinq minutes sans attendre).
    struct HorlogeDeBanc(std::sync::atomic::AtomicU64);

    impl crate::horloge::Horloge for HorlogeDeBanc {
        fn millis(&self) -> u64 {
            self.0.load(std::sync::atomic::Ordering::SeqCst)
        }
    }

    impl HorlogeDeBanc {
        fn avancer(&self, millis: u64) {
            self.0
                .fetch_add(millis, std::sync::atomic::Ordering::SeqCst);
        }
    }

    impl Banc {
        fn nouveau(nom: &str, contenu: &[u8]) -> Self {
            let racine = std::env::temp_dir().join(format!("kdocs-test-session-{nom}"));
            let _ = std::fs::remove_dir_all(&racine);
            let emplacements = Emplacements::depuis_racine(racine.clone());
            std::fs::create_dir_all(emplacements.connecteur()).expect("dossier du connecteur");
            Self {
                racine,
                emplacements,
                journal: Arc::new(JournalMemoire::default()),
                horloge: Arc::new(HorlogeDeBanc(std::sync::atomic::AtomicU64::new(
                    1_700_000_000_000,
                ))),
                client: ClientDeBanc::nouveau(contenu),
            }
        }

        fn session(&self) -> Session {
            let file = GestionnaireFileEnvoi::nouveau(
                self.emplacements.file(),
                self.client.clone(),
                self.journal.clone(),
                self.horloge.clone(),
            )
            .avec_stabilite(Duration::from_millis(200), Duration::from_millis(10));
            Session::ouvrir(
                &self.emplacements,
                42,
                self.client.clone(),
                file,
                self.journal.clone(),
                self.horloge.clone(),
            )
            .expect("session ouverte")
        }

        fn nettoyer(&self) {
            let _ = std::fs::remove_dir_all(&self.racine);
        }
    }

    #[test]
    fn l_ouverture_telecharge_dans_le_dossier_de_travail_et_signale() {
        let banc = Banc::nouveau("ouverture", b"version 1");
        let session = banc.session();

        assert!(session.chemin().is_file(), "le document de travail existe");
        assert_eq!(
            session.chemin().file_name().and_then(|nom| nom.to_str()),
            Some("Rapport annuel.docx")
        );
        assert_eq!(session.version(), 1);
        assert!(banc.journal.contient("téléchargement"));
        assert_eq!(banc.client.gestes(), vec![Geste::Ouverture]);

        banc.nettoyer();
    }

    #[test]
    fn un_enregistrement_cree_une_version_avec_sa_base() {
        let banc = Banc::nouveau("enregistrement", b"version 1");
        let mut session = banc.session();
        assert_eq!(session.controler(false), Ok(Controle::ZeroDelta));
        // Premier contrôle : la signature vient d'être posée, rien n'a bougé.

        std::fs::write(session.chemin(), b"version 2 enregistree").expect("enregistrement");
        let controle = session.controler(true).expect("contrôle");
        assert_eq!(controle, Controle::Enregistre);

        let depots = banc.client.depots();
        assert_eq!(depots.len(), 1);
        assert_eq!(depots[0].0, 42);
        assert_eq!(depots[0].2, 1, "version de base = version téléchargée");
        assert_eq!(session.version(), 2);

        banc.nettoyer();
    }

    #[test]
    fn un_contenu_identique_est_zero_delta() {
        let banc = Banc::nouveau("zero", b"identique");
        let mut session = banc.session();
        // Office réenregistre parfois sans changer un octet : le fichier change de date, pas de
        // contenu. Aucune version ne doit être créée.
        std::fs::write(session.chemin(), b"identique").expect("réécriture");

        assert_eq!(session.controler(true), Ok(Controle::ZeroDelta));
        assert!(
            banc.client.depots().is_empty(),
            "aucune version pour un contenu identique"
        );

        banc.nettoyer();
    }

    #[test]
    fn hors_ligne_le_travail_reste_sur_le_poste() {
        let banc = Banc::nouveau("hors-ligne", b"version 1");
        let mut session = banc.session();
        if let Ok(mut echecs) = banc.client.echecs.lock() {
            *echecs = 1;
        }
        std::fs::write(session.chemin(), b"version hors ligne").expect("enregistrement");
        session.controler(true).expect("contrôle");
        // Office se ferme alors que l'envoi n'a pas abouti : le travail reste sur le poste.
        assert_eq!(session.controler(false), Ok(Controle::Ferme));

        let bilan = session.terminer().expect("fin de session");
        assert!(!bilan.purge, "jamais de purge sans confirmation du serveur");
        assert_eq!(bilan.envois_en_attente, 1);
        assert!(session.chemin().is_file(), "le travail est conservé");
        assert!(banc.journal.contient("CONSERVÉ"));

        banc.nettoyer();
    }

    /** Le bail d'ouverture serveur dure 10 minutes : le connecteur le repousse toutes les 5. */
    #[test]
    fn l_ouverture_est_prolongee_toutes_les_cinq_minutes() {
        let banc = Banc::nouveau("maintien", b"version 1");
        let mut session = banc.session();
        assert_eq!(banc.client.gestes(), vec![Geste::Ouverture]);

        // Un premier tour sans attente ne renvoie pas de signal.
        session.controler(true).expect("contrôle");
        session.prolonger_ouverture();
        assert_eq!(banc.client.gestes(), vec![Geste::Ouverture]);

        // Cinq minutes plus tard, le bail est repoussé.
        banc.horloge.avancer(300_000);
        session.prolonger_ouverture();
        assert_eq!(
            banc.client.gestes(),
            vec![Geste::Ouverture, Geste::Signal],
            "l’ouverture est maintenue côté serveur"
        );

        // Deux tours dans la même minute n'en renvoient pas deux.
        banc.horloge.avancer(1_000);
        session.prolonger_ouverture();
        assert_eq!(banc.client.gestes().len(), 2);

        banc.nettoyer();
    }

    #[test]
    fn la_purge_attend_la_fermeture_et_la_confirmation() {
        let banc = Banc::nouveau("purge", b"version 1");
        let mut session = banc.session();
        std::fs::write(session.chemin(), b"version 2").expect("enregistrement");

        session.controler(true).expect("contrôle");
        // Office tient encore le document : rien n'est purgé, même si l'envoi est confirmé.
        let refus = session.terminer().expect("fin de session");
        assert!(!refus.purge);
        assert_eq!(refus.envois_en_attente, 0);
        assert!(
            session.chemin().is_file(),
            "jamais de purge pendant l’édition"
        );
        assert!(banc.journal.contient("purge reportée"));

        // Fermeture d'Office, puis purge après confirmation.
        assert_eq!(session.controler(false), Ok(Controle::Ferme));
        let bilan = session.terminer().expect("fin de session");

        assert!(bilan.purge);
        assert!(!session.chemin().exists(), "document de travail purgé");
        assert!(
            !session.dossier().join(NOM_ETAT).exists(),
            "état local purgé"
        );
        assert!(banc.journal.contient("purgé"));
        assert!(banc.client.gestes().contains(&Geste::Fermeture));

        banc.nettoyer();
    }

    #[test]
    fn la_fermeture_d_office_est_detectee_au_controle() {
        let banc = Banc::nouveau("fermeture", b"version 1");
        let mut session = banc.session();
        // Premier contrôle : le contenu est celui du téléchargement, donc zéro delta.
        assert_eq!(session.controler(true), Ok(Controle::ZeroDelta));
        assert!(!session.est_ferme());
        assert_eq!(session.controler(false), Ok(Controle::Ferme));
        assert!(session.est_ferme());

        banc.nettoyer();
    }
}
