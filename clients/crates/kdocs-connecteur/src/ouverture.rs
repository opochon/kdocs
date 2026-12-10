//! Session d'ouverture : télécharger, ouvrir dans Office, surveiller, envoyer, purger.
//!
//! Une session = un document. Elle ne détruit jamais le travail de l'utilisateur :
//! - le document est écrit **en clair** dans `Travail\<id>` (décision du 09.12) ;
//! - chaque enregistrement part en version avec sa version de base ; un conflit devient une
//!   version parallèle côté serveur, jamais un écrasement ;
//! - un contenu identique à la version connue ne crée rien (« zéro delta ») ;
//! - hors ligne, la file garde tout et reprend au retour ;
//! - la purge n'a lieu qu'après **fermeture d'Office** *et* **confirmation du serveur**
//!   (`kdocs_core::purge::peut_purger`, règle du socle) ;
//! - la fermeture ne se conclut pas sur une seule lecture : une session ne se termine que si
//!   l'application a réellement pris le fichier (verrou observé) ou si le fichier a été modifié,
//!   et seulement après plusieurs lectures exclusives réussies et espacées (`Suivi`) ;
//! - un fichier qu'aucune application n'a tenu n'est jamais purgé : au bout du délai de démarrage,
//!   il est conservé et le journal le dit (correctif du 10.12.2026).

use crate::emplacements::Emplacements;
use crate::erreur::ErreurCli;
use crate::file_envoi::{GestionnaireFileEnvoi, MiseEnFile};
use crate::horloge::HorlogePartagee;
use crate::journal::{JournalPartage, Niveau};
use crate::noms;
use crate::serveur::{ClientEdition, EtatDocument, Geste};
use kdocs_core::contenu::EmpreinteContenu;
use kdocs_core::delta::{self, Decision};
use kdocs_core::purge;
use serde::{Deserialize, Serialize};
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::time::Duration;

/// Nom du fichier d'état posé à côté du document de travail.
pub const NOM_ETAT: &str = ".kdocs-etat.json";

/// Cadence d'observation du document (l'utilisateur n'attend jamais : c'est une lecture d'état).
pub const CADENCE: Duration = Duration::from_secs(2);

/// Délai laissé à l'application pour prendre le fichier, par défaut.
///
/// Word met plusieurs secondes à démarrer, et davantage sur un gros document : une première lecture
/// ne prouve rien. Au-delà de ce délai, la session s'arrête **sans purger** (règle du 10.12.2026).
pub const DELAI_DEMARRAGE: Duration = Duration::from_secs(180);

/// Nombre de lectures exclusives réussies qui font une fermeture.
pub const CONFIRMATIONS_LIBERATION: u32 = 3;

/// Espacement minimal entre deux lectures exclusives de confirmation.
///
/// Word relâche et reprend son verrou pendant un enregistrement : trois lectures à deux secondes
/// d'intervalle ne peuvent pas tomber dans ce trou.
pub const ESPACEMENT_LIBERATION: Duration = Duration::from_secs(2);

/// Réglages de la veille : réglables pour un poste lent ou pour le banc de tests.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Reglages {
    /// Intervalle entre deux observations.
    pub cadence: Duration,
    /// Temps laissé à l'application pour prendre le fichier.
    pub delai_demarrage: Duration,
    /// Intervalle minimal entre deux lectures exclusives de confirmation.
    pub espacement_liberation: Duration,
    /// Lectures exclusives réussies qui font une fermeture (jamais moins de deux).
    pub confirmations_liberation: u32,
}

impl Default for Reglages {
    fn default() -> Self {
        Self {
            cadence: CADENCE,
            delai_demarrage: DELAI_DEMARRAGE,
            espacement_liberation: ESPACEMENT_LIBERATION,
            confirmations_liberation: CONFIRMATIONS_LIBERATION,
        }
    }
}

impl Reglages {
    /// Réglages du poste : les valeurs par défaut, avec `KDOCS_DELAI_DEMARRAGE_S` pour allonger le
    /// délai de démarrage sur un poste lent (valeur en secondes, entière et positive).
    pub fn du_poste() -> Self {
        let mut reglages = Self::default();
        if let Ok(valeur) = std::env::var("KDOCS_DELAI_DEMARRAGE_S")
            && let Ok(secondes) = valeur.trim().parse::<u64>()
            && secondes > 0
        {
            reglages.delai_demarrage = Duration::from_secs(secondes);
        }
        reglages
    }

    fn en_millis(duree: Duration) -> u64 {
        u64::try_from(duree.as_millis()).unwrap_or(u64::MAX)
    }
}

/// État local d'un document ouvert : il identifie le fichier comme nôtre avant toute purge.
#[derive(Clone, Debug, Serialize, Deserialize, PartialEq, Eq)]
pub struct EtatLocal {
    pub document: u32,
    pub nom: String,
    pub empreinte: String,
    pub version: u32,
    pub ouvert_le_ms: u64,
    /// Vrai dès qu'une application a réellement pris le fichier (verrou ou modification).
    ///
    /// Un dossier laissé par une session interrompue n'est balayé que si cette preuve existe :
    /// on ne purge jamais un fichier qu'aucune application n'a tenu.
    #[serde(default)]
    pub edition_vue: bool,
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
    /// Aucune application n'a encore pris le fichier : on attend, sans rien conclure.
    Demarrage,
    /// Le délai de démarrage est passé sans verrou ni modification : jamais ouvert.
    JamaisOuvert,
    /// Fermeture constatée par plusieurs lectures exclusives réussies, espacées.
    Ferme,
}

/// Bilan de fin de session.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Bilan {
    pub purge: bool,
    pub envois_en_attente: usize,
    /// Vrai quand la session s'arrête parce qu'aucune application n'a ouvert le fichier.
    pub jamais_ouvert: bool,
}

/// Ce que la veille conclut à chaque observation.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Etape {
    /// Aucune application n'a encore pris le fichier : on attend, sans rien conclure.
    Demarrage,
    /// L'édition est constatée (verrou ou modification) : on surveille la fermeture.
    Edition,
    /// Le délai de démarrage est passé sans verrou ni modification : jamais ouvert.
    JamaisOuvert,
    /// Fermeture constatée durablement : plusieurs lectures exclusives réussies, espacées.
    Ferme,
}

/// Machine d'états de la veille : elle seule décide qu'une session d'édition est terminée.
///
/// Règle du 10.12.2026, après le test réel sur M2 où Word n'avait pas eu le temps d'ouvrir le
/// fichier :
/// 1. une session ne se termine que si l'application a réellement pris le fichier (verrou
///    d'écriture observé) **ou** si le fichier a été modifié depuis le téléchargement ;
/// 2. tant que ni l'un ni l'autre n'a été vu, on attend (délai de démarrage réglable) ; au-delà,
///    on ne purge pas : le document de travail est conservé et le journal le dit ;
/// 3. après un verrou, la fin se constate par plusieurs lectures exclusives réussies et espacées —
///    une seule ne vaut rien, Word relâche et reprend son verrou pendant un enregistrement.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Suivi {
    debut_ms: u64,
    delai_demarrage_ms: u64,
    espacement_ms: u64,
    confirmations_requises: u32,
    verrou_vu: bool,
    modification_vue: bool,
    confirmations: u32,
    derniere_liberation_ms: Option<u64>,
}

impl Suivi {
    /// Nouvelle veille, ouverte à `debut_ms` (instant du téléchargement).
    pub fn nouveau(debut_ms: u64, reglages: &Reglages) -> Self {
        Self {
            debut_ms,
            delai_demarrage_ms: Reglages::en_millis(reglages.delai_demarrage),
            espacement_ms: Reglages::en_millis(reglages.espacement_liberation),
            // Une seule lecture ne prouve jamais une fermeture : deux au minimum.
            confirmations_requises: reglages.confirmations_liberation.max(2),
            verrou_vu: false,
            modification_vue: false,
            confirmations: 0,
            derniere_liberation_ms: None,
        }
    }

    /// Vrai dès que l'application a réellement pris le fichier (verrou vu ou contenu modifié).
    pub fn edition_constatee(&self) -> bool {
        self.verrou_vu || self.modification_vue
    }

    /// Observe un tour.
    ///
    /// `tenu` dit que le fichier est verrouillé en écriture (lecture exclusive refusée) ; `modifie`
    /// qu'il a changé depuis le téléchargement ou le dernier tour. Aucun effet de bord : tout se
    /// décide ici, et le banc peut rejouer une fermeture sans attendre six secondes.
    pub fn observer(&mut self, maintenant_ms: u64, tenu: bool, modifie: bool) -> Etape {
        if modifie {
            self.modification_vue = true;
        }
        if tenu {
            self.verrou_vu = true;
        }

        if self.edition_constatee() {
            if tenu || modifie {
                // L'application travaille encore : la série de lectures exclusives repart de zéro.
                self.confirmations = 0;
                self.derniere_liberation_ms = None;
                return Etape::Edition;
            }
            match self.derniere_liberation_ms {
                None => {
                    self.confirmations = 1;
                    self.derniere_liberation_ms = Some(maintenant_ms);
                }
                Some(derniere) if maintenant_ms.saturating_sub(derniere) >= self.espacement_ms => {
                    self.confirmations = self.confirmations.saturating_add(1);
                    self.derniere_liberation_ms = Some(maintenant_ms);
                }
                Some(_) => {}
            }
            return if self.confirmations >= self.confirmations_requises {
                Etape::Ferme
            } else {
                Etape::Edition
            };
        }

        if maintenant_ms.saturating_sub(self.debut_ms) >= self.delai_demarrage_ms {
            Etape::JamaisOuvert
        } else {
            Etape::Demarrage
        }
    }
}

#[cfg(test)]
mod tests_suivi {
    use super::*;

    fn reglages() -> Reglages {
        Reglages {
            cadence: Duration::from_secs(2),
            delai_demarrage: Duration::from_secs(180),
            espacement_liberation: Duration::from_secs(2),
            confirmations_liberation: 3,
        }
    }

    /// Le défaut du 10.12 : sans verrou ni modification, la session ne doit jamais se terminer.
    #[test]
    fn sans_verrou_ni_modification_le_demarrage_expire_sans_purge() {
        let mut suivi = Suivi::nouveau(0, &reglages());
        assert_eq!(suivi.observer(0, false, false), Etape::Demarrage);
        assert_eq!(suivi.observer(179_999, false, false), Etape::Demarrage);
        assert_eq!(suivi.observer(180_000, false, false), Etape::JamaisOuvert);
        assert!(!suivi.edition_constatee());
    }

    #[test]
    fn une_seule_lecture_exclusive_ne_termine_pas() {
        let mut suivi = Suivi::nouveau(0, &reglages());
        assert_eq!(suivi.observer(1_000, true, false), Etape::Edition);
        assert_eq!(suivi.observer(3_000, false, false), Etape::Edition);
        assert_ne!(suivi.observer(3_001, false, false), Etape::Ferme);
    }

    #[test]
    fn un_verrou_puis_une_liberation_durable_termine() {
        let mut suivi = Suivi::nouveau(0, &reglages());
        assert_eq!(suivi.observer(1_000, true, false), Etape::Edition);
        assert!(suivi.edition_constatee());
        assert_eq!(suivi.observer(3_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(5_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(7_000, false, false), Etape::Ferme);
        // Une fois fermé, on le reste.
        assert_eq!(suivi.observer(9_000, false, false), Etape::Ferme);
    }

    #[test]
    fn des_lectures_trop_rapprochees_ne_valent_pas_une_fermeture() {
        let mut suivi = Suivi::nouveau(0, &reglages());
        assert_eq!(suivi.observer(1_000, true, false), Etape::Edition);
        for instant in [3_000, 3_001, 3_002, 3_003, 3_004] {
            assert_eq!(suivi.observer(instant, false, false), Etape::Edition);
        }
        assert_eq!(suivi.observer(5_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(7_000, false, false), Etape::Ferme);
    }

    #[test]
    fn une_relache_breve_pendant_un_enregistrement_ne_termine_pas() {
        let mut suivi = Suivi::nouveau(0, &reglages());
        assert_eq!(suivi.observer(0, true, false), Etape::Edition);
        assert_eq!(suivi.observer(2_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(4_000, false, false), Etape::Edition);
        // Word reprend le verrou avant la troisième lecture : la série repart de zéro.
        assert_eq!(suivi.observer(5_000, true, false), Etape::Edition);
        assert_eq!(suivi.observer(7_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(8_000, false, true), Etape::Edition);
        assert_eq!(suivi.observer(10_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(12_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(14_000, false, false), Etape::Ferme);
    }

    #[test]
    fn une_modification_sans_verrou_compte_comme_une_edition() {
        let mut suivi = Suivi::nouveau(0, &reglages());
        assert_eq!(suivi.observer(1_000, false, false), Etape::Demarrage);
        assert_eq!(suivi.observer(2_000, false, true), Etape::Edition);
        assert!(suivi.edition_constatee());
        assert_eq!(suivi.observer(4_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(6_000, false, false), Etape::Edition);
        assert_eq!(suivi.observer(8_000, false, false), Etape::Ferme);
    }
}

/// Ce que la session ne doit pas refaire à chaque tour : la dernière signature observée.
struct Observation {
    longueur: u64,
    date: Option<std::time::SystemTime>,
    /// SHA-256 des octets : c'est l'empreinte que le serveur connaît de la version.
    empreinte: String,
    /// Empreinte de contenu : ce qui décide du zéro delta (métadonnées d'enregistrement ignorées).
    contenu: EmpreinteContenu,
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
    /// Dernière empreinte connue du serveur (ou dernière livrée) : SHA-256 des octets, celui que le
    /// serveur stocke avec la version. Il n'est **pas** comparé pour le zéro delta.
    derniere_empreinte: String,
    /// Empreinte de contenu de la dernière version connue : elle seule décide du zéro delta.
    derniere_empreinte_contenu: EmpreinteContenu,
    /// Dernière version confirmée par le serveur.
    version: u32,
    /// Dernière signature observée du fichier de travail.
    observation: Option<Observation>,
    /// Machine d'états de la veille : elle seule décide qu'une session d'édition est terminée.
    suivi: Suivi,
    /// Réglages de la veille (délai de démarrage, cadence, confirmations).
    reglages: Reglages,
    /// Instant d'ouverture de la session, base du délai de démarrage.
    ouvert_le_ms: u64,
    /// Vrai quand l'état local a déjà été marqué « édition constatée ».
    edition_consignee: bool,
    /// Vrai quand la session s'arrête parce qu'aucune application n'a ouvert le fichier.
    jamais_ouvert: bool,
    /// Vrai après une fermeture constatée durablement (jamais avant).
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

        let ouvert_le_ms = horloge.millis();
        let etat_local = EtatLocal {
            document,
            nom: nom.clone(),
            empreinte: telechargement.empreinte.clone(),
            version: telechargement.version,
            ouvert_le_ms,
            edition_vue: false,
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

        // La signature du téléchargement est la référence : tout changement ultérieur est une
        // écriture de l'application, jamais une fausse modification au premier tour.
        let empreinte_contenu = match EmpreinteContenu::calculer_fichier(&chemin) {
            Ok(empreinte) => empreinte,
            Err(erreur) => {
                // Le document vient d'être téléchargé : un échec de lecture est anormal. On retombe
                // sur une empreinte qui ne pourra pas coïncider avec un contenu réel (donc : toute
                // modification créera une version), jamais sur un faux « zéro delta ».
                journal.noter(
                    Niveau::Avertissement,
                    "ouverture",
                    &format!(
                        "empreinte de contenu de {} illisible : {erreur}",
                        chemin.display()
                    ),
                );
                EmpreinteContenu::calculer_octets(None, telechargement.empreinte.as_bytes())
            }
        };
        let observation = signature(&chemin).map(|(longueur, date)| Observation {
            longueur,
            date,
            empreinte: telechargement.empreinte.clone(),
            contenu: empreinte_contenu.clone(),
        });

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
            derniere_empreinte_contenu: empreinte_contenu,
            version: telechargement.version,
            observation,
            suivi: Suivi::nouveau(ouvert_le_ms, &Reglages::default()),
            reglages: Reglages::default(),
            ouvert_le_ms,
            edition_consignee: false,
            jamais_ouvert: false,
            ferme: false,
            dernier_signal_ms: ouvert_le_ms,
        })
    }

    /// Règle la veille (délai de démarrage, cadence, confirmations) : un poste lent, un banc.
    pub fn avec_reglages(mut self, reglages: Reglages) -> Self {
        self.suivi = Suivi::nouveau(self.ouvert_le_ms, &reglages);
        self.reglages = reglages;
        self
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

    /// Observe le document : enregistrement, zéro delta, démarrage, fermeture.
    ///
    /// `tenu` dit si une application tient le fichier en écriture (lecture exclusive refusée). Il est
    /// transmis tel quel à `Suivi` : c'est la machine d'états, et elle seule, qui conclut la
    /// fermeture (plusieurs lectures exclusives réussies et espacées, après une édition constatée).
    pub fn controler(&mut self, tenu: bool) -> Result<Controle, ErreurCli> {
        if !self.chemin.is_file() {
            self.journal.noter(
                Niveau::Avertissement,
                "ouverture",
                &format!("document de travail {} disparu", self.chemin.display()),
            );
            return Ok(Controle::Disparu);
        }

        let signature = signature(&self.chemin);
        match (&self.observation, &signature) {
            // Première lecture : c'est l'état du téléchargement, pas une modification.
            (None, Some((longueur, date))) => {
                self.observation = Some(Observation {
                    longueur: *longueur,
                    date: *date,
                    empreinte: self.derniere_empreinte.clone(),
                    contenu: self.derniere_empreinte_contenu.clone(),
                });
            }
            (Some(observation), Some((longueur, date)))
                if observation.longueur == *longueur && observation.date == *date => {}
            (Some(_), Some(_)) => {
                // Le fichier a bougé : on lit ses octets (l'empreinte du serveur) et son contenu
                // (ce qui décide du zéro delta).
                let empreinte =
                    match kdocs_core::empreinte::Empreinte::calculer_fichier(&self.chemin) {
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
                let empreinte_contenu = match EmpreinteContenu::calculer_fichier(&self.chemin) {
                    Ok(empreinte) => empreinte,
                    Err(erreur) => {
                        // Une lecture incomplète ne doit jamais conclure au zéro delta : on retombe
                        // sur une empreinte qui ne coïncidera pas avec un contenu réel.
                        self.journal.noter(
                            Niveau::Avertissement,
                            "ouverture",
                            &format!("empreinte de contenu illisible : {erreur}"),
                        );
                        EmpreinteContenu::calculer_octets(None, empreinte.as_str().as_bytes())
                    }
                };
                self.observation = signature.map(|(longueur, date)| Observation {
                    longueur,
                    date,
                    empreinte: empreinte.as_str().to_string(),
                    contenu: empreinte_contenu.clone(),
                });

                let controle = match delta::decider(
                    Some(&self.derniere_empreinte_contenu),
                    &empreinte_contenu,
                ) {
                    Decision::ZeroDelta => {
                        self.journal.noter(
                            Niveau::Info,
                            "ouverture",
                            &format!(
                                "document {} : zéro delta (contenu identique à la version v{})",
                                self.document, self.version
                            ),
                        );
                        Controle::ZeroDelta
                    }
                    Decision::Creer => {
                        self.enregistrer(empreinte.as_str(), &empreinte_contenu)?;
                        Controle::Enregistre
                    }
                };
                // La machine d'états voit l'écriture, puis l'état local la consigne.
                let conclusion = self.conclure(tenu, true, controle);
                self.consigner_edition();
                return Ok(conclusion);
            }
            (_, None) => {
                self.journal.noter(
                    Niveau::Avertissement,
                    "ouverture",
                    &format!(
                        "la date de {} est illisible : le document n’a pas pu être comparé",
                        self.chemin.display()
                    ),
                );
                return Ok(Controle::EnCours);
            }
        }

        let conclusion = self.conclure(tenu, false, Controle::EnCours);
        self.consigner_edition();
        Ok(conclusion)
    }

    /// Fait avancer la machine d'états et traduit sa conclusion.
    fn conclure(&mut self, tenu: bool, modifie: bool, controle: Controle) -> Controle {
        match self.suivi.observer(self.horloge.millis(), tenu, modifie) {
            Etape::Ferme => {
                self.ferme = true;
                Controle::Ferme
            }
            Etape::JamaisOuvert => {
                self.jamais_ouvert = true;
                Controle::JamaisOuvert
            }
            Etape::Demarrage => Controle::Demarrage,
            Etape::Edition => controle,
        }
    }

    /// Inscrit dans l'état local que l'édition a réellement commencé.
    ///
    /// Le balayage des dossiers laissés par une session interrompue ne purge que ceux qui portent
    /// cette preuve : un fichier qu'aucune application n'a tenu n'est jamais supprimé par une autre
    /// session. L'écriture n'a lieu qu'une fois par session ; un échec est nommé, jamais bloquant.
    fn consigner_edition(&mut self) {
        if self.edition_consignee || !self.suivi.edition_constatee() {
            return;
        }
        self.edition_consignee = true;
        let etat = EtatLocal {
            document: self.document,
            nom: self.nom.clone(),
            empreinte: self.derniere_empreinte.clone(),
            version: self.version,
            ouvert_le_ms: self.ouvert_le_ms,
            edition_vue: true,
        };
        if let Err(erreur) = ecrire_etat(&self.dossier, &etat) {
            self.journal.noter(
                Niveau::Avertissement,
                "ouverture",
                &format!("l’état local n’a pas pu être mis à jour : {erreur}"),
            );
        }
    }

    /// Met l'enregistrement courant en file et tente l'envoi tout de suite.
    ///
    /// `empreinte` est le SHA-256 des octets (celui que le serveur stockera avec la version) ;
    /// `contenu` est l'empreinte de contenu, qui devient la référence du zéro delta une fois la
    /// version livrée.
    fn enregistrer(
        &mut self,
        empreinte: &str,
        contenu: &EmpreinteContenu,
    ) -> Result<(), ErreurCli> {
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
                self.derniere_empreinte_contenu = contenu.clone();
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
                self.derniere_empreinte_contenu = contenu.clone();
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
            // L'image observée est celle qui vient d'être livrée : elle devient la référence des
            // deux empreintes (octets pour le serveur, contenu pour le zéro delta).
            if let Some(observation) = &self.observation {
                self.derniere_empreinte = observation.empreinte.clone();
                self.derniere_empreinte_contenu = observation.contenu.clone();
            }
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

        let present = self.chemin.is_file();
        // La confirmation porte sur le **contenu** : un réenregistrement qui n'a changé que les
        // métadonnées du paquet a le même contenu que la version du serveur (zéro delta), et le
        // document de travail peut donc être purgé sans rien perdre.
        let empreinte_locale = if present {
            EmpreinteContenu::calculer_fichier(&self.chemin).ok()
        } else {
            None
        };
        let confirme = en_attente == 0
            && empreinte_locale
                .as_ref()
                .is_some_and(|empreinte| *empreinte == self.derniere_empreinte_contenu);

        // Trois conditions depuis le correctif du 10.12 : fermeture constatée durablement,
        // confirmation du serveur, et **édition prouvée** (verrou observé ou fichier modifié).
        // `self.ferme` n'est vrai qu'après `Suivi::Ferme` ; la vérification est refaite ici pour
        // qu'aucun appelant ne puisse purger un fichier qu'aucune application n'a tenu.
        let edition_prouvee = self.suivi.edition_constatee();
        let mut purge_faite = false;

        if !present {
            self.journal.noter(
                Niveau::Info,
                "purge",
                &format!(
                    "document {} : le document de travail a disparu, rien à purger",
                    self.document
                ),
            );
        } else {
            match purge::peut_purger(self.ferme && edition_prouvee, confirme) {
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
                    let raison = match motif {
                        purge::Motif::EnvoiNonConfirme => format!(
                            "{en_attente} envoi(s) en attente : le document de travail est CONSERVÉ dans {}",
                            self.dossier.display()
                        ),
                        purge::Motif::EnCours if !edition_prouvee => format!(
                            "le document de travail est CONSERVÉ dans {} : l’application n’a jamais ouvert le fichier",
                            self.dossier.display()
                        ),
                        purge::Motif::EnCours => {
                            "Office tient encore le document : purge reportée".to_string()
                        }
                    };
                    self.journal.noter(Niveau::Avertissement, "purge", &raison);
                }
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
            jamais_ouvert: self.jamais_ouvert,
        })
    }

    /// Boucle de veille : bloque jusqu'à la fermeture durable de l'application.
    ///
    /// Trois issues, jamais confondues :
    /// - l'édition a été constatée (verrou ou modification), puis l'application a durablement
    ///   libéré le fichier : la session se termine normalement (purge si le serveur a confirmé) ;
    /// - aucune application n'a pris le fichier dans le délai de démarrage : on s'arrête **sans
    ///   purger**, le document de travail est conservé ;
    /// - le document de travail a disparu : plus rien à purger.
    pub fn veiller(&mut self) -> Result<Option<Bilan>, ErreurCli> {
        loop {
            let tenu = crate::plateforme::fichier_tenu(&self.chemin);
            match self.controler(tenu)? {
                Controle::Disparu | Controle::Ferme => return Ok(Some(self.terminer()?)),
                Controle::JamaisOuvert => {
                    self.journal.noter(
                        Niveau::Avertissement,
                        "ouverture",
                        &format!(
                            "document {} : l’application n’a jamais ouvert le fichier ({} s) ; \
                             le document de travail est CONSERVÉ dans {}",
                            self.document,
                            self.reglages.delai_demarrage.as_secs(),
                            self.dossier.display()
                        ),
                    );
                    return Ok(Some(self.terminer()?));
                }
                Controle::Demarrage
                | Controle::EnCours
                | Controle::Enregistre
                | Controle::ZeroDelta => {}
            }
            self.prolonger_ouverture();
            self.purger_orphelins();
            std::thread::sleep(self.reglages.cadence);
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
            if !etat.edition_vue {
                // Aucune application n'a tenu ce document (arrêt pendant le démarrage de Word) :
                // il est conservé. On ne purge jamais un fichier qu'aucune application n'a tenu.
                continue;
            }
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

    /// Réglages du banc : mêmes règles, délais raccourcis pour rejouer la fermeture sans attendre.
    const REGLAGES_BANC: Reglages = Reglages {
        cadence: Duration::from_millis(20),
        delai_demarrage: Duration::from_secs(180),
        espacement_liberation: Duration::from_millis(10),
        confirmations_liberation: 3,
    };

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
            .avec_reglages(REGLAGES_BANC)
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
        // Premier contrôle : la signature du téléchargement est posée, rien n'a bougé.
        assert_eq!(session.controler(false), Ok(Controle::Demarrage));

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
        // Premier contrôle : la signature du téléchargement est posée.
        assert_eq!(session.controler(true), Ok(Controle::EnCours));
        // Office réenregistre parfois sans changer un octet : le fichier change de date, pas de
        // contenu. Aucune version ne doit être créée.
        std::fs::write(session.chemin(), b"identique").expect("réécriture");
        toucher_sans_changer(session.chemin());

        assert_eq!(session.controler(true), Ok(Controle::ZeroDelta));
        assert!(
            banc.client.depots().is_empty(),
            "aucune version pour un contenu identique"
        );

        banc.nettoyer();
    }

    /// Fichier réel déposé par le test sur M3 : les trois états du même document (enregistré,
    /// réenregistré sans changement, modifié).
    fn donnee(nom: &str) -> PathBuf {
        Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("..")
            .join("kdocs-core")
            .join("tests")
            .join("donnees")
            .join(nom)
    }

    /// Le défaut du test réel du 10.12 (document 134) : un réenregistrement SANS changement créait
    /// une version, parce que LibreOffice réécrit les métadonnées du paquet. Le contenu, lui, n'a pas
    /// bougé : zéro delta, aucune version, et le document de travail reste purgeable.
    #[test]
    fn un_reenregistrement_sans_changement_ne_cree_pas_de_version() {
        let initial = std::fs::read(donnee("libreoffice-enregistre.docx")).expect("fixture");
        let banc = Banc::nouveau("zero-delta-reel", &initial);
        let mut session = banc.session();
        assert_eq!(session.controler(false), Ok(Controle::Demarrage));

        std::fs::copy(
            donnee("libreoffice-reenregistre-sans-changement.docx"),
            session.chemin(),
        )
        .expect("réenregistrement");
        assert_eq!(
            session.controler(true),
            Ok(Controle::ZeroDelta),
            "même contenu : aucune version"
        );
        assert!(
            banc.client.depots().is_empty(),
            "aucune version pour un réenregistrement à vide"
        );
        assert!(banc.journal.contient("zéro delta"));

        // Une vraie modification, elle, doit créer une version.
        std::fs::copy(donnee("libreoffice-modification-1.docx"), session.chemin())
            .expect("modification");
        assert_eq!(session.controler(true), Ok(Controle::Enregistre));
        assert_eq!(banc.client.depots().len(), 1);
        assert_eq!(session.version(), 2);

        // Fermeture durable après confirmation : le contenu envoyé est celui du serveur.
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::Ferme));
        let bilan = session.terminer().expect("fin de session");
        assert!(bilan.purge, "contenu confirmé par le serveur");
        assert!(!session.chemin().exists(), "document de travail purgé");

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
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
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

    /// Force une date de modification différente sans changer un octet (ce que fait Office quand
    /// il réenregistre un contenu identique).
    fn toucher_sans_changer(chemin: &Path) {
        let fichier = std::fs::OpenOptions::new()
            .write(true)
            .open(chemin)
            .expect("ouverture en écriture");
        let date = std::time::SystemTime::now() + Duration::from_secs(5);
        fichier.set_modified(date).expect("date de modification");
    }

    #[test]
    fn la_purge_attend_la_fermeture_et_la_confirmation() {
        let banc = Banc::nouveau("purge", b"version 1");
        let mut session = banc.session();
        std::fs::write(session.chemin(), b"version 2 enregistree").expect("enregistrement");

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

        // Fermeture d'Office : trois lectures exclusives réussies, espacées, puis purge.
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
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

    /// Le défaut du 10.12 sur M2 : Word n'avait pas encore ouvert le fichier que le connecteur
    /// concluait déjà à la fermeture et purgeait. Une seule lecture exclusive ne vaut rien.
    #[test]
    fn sans_verrou_ni_modification_le_document_n_est_jamais_purge() {
        let banc = Banc::nouveau("jamais-ouvert", b"version 1");
        let mut session = banc.session();

        assert_eq!(session.controler(false), Ok(Controle::Demarrage));
        assert!(!session.est_ferme());

        // Le délai de démarrage passe sans qu'aucune application n'ait pris le fichier.
        banc.horloge
            .avancer(u64::try_from(DELAI_DEMARRAGE.as_millis()).unwrap_or(u64::MAX));
        assert_eq!(session.controler(false), Ok(Controle::JamaisOuvert));

        let bilan = session.terminer().expect("fin de session");
        assert!(
            !bilan.purge,
            "jamais de purge d’un fichier qu’aucune application n’a tenu"
        );
        assert!(bilan.jamais_ouvert);
        assert!(
            session.chemin().is_file(),
            "le document de travail est conservé"
        );
        assert!(
            banc.journal
                .contient("l’application n’a jamais ouvert le fichier")
        );

        banc.nettoyer();
    }

    #[test]
    fn un_verrou_puis_une_liberation_durable_termine_la_session() {
        let banc = Banc::nouveau("verrou", b"version 1");
        let mut session = banc.session();

        // Word a pris le fichier.
        assert_eq!(session.controler(true), Ok(Controle::EnCours));
        assert!(!session.est_ferme());

        // Une seule lecture exclusive réussie ne suffit pas.
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        assert!(!session.est_ferme());

        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        assert!(!session.est_ferme(), "deux lectures ne suffisent pas");

        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::Ferme));
        assert!(session.est_ferme());

        let bilan = session.terminer().expect("fin de session");
        assert!(bilan.purge, "fermeture constatée et envoi confirmé");
        assert!(!session.chemin().exists());

        banc.nettoyer();
    }

    #[test]
    fn une_relache_breve_pendant_un_enregistrement_ne_termine_pas() {
        let banc = Banc::nouveau("relache", b"version 1");
        let mut session = banc.session();

        assert_eq!(session.controler(true), Ok(Controle::EnCours));
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::EnCours));

        // Word reprend son verrou pour finir d'écrire : la série repart de zéro.
        assert_eq!(session.controler(true), Ok(Controle::EnCours));
        assert!(!session.est_ferme());

        // Et le fichier change pendant l'enregistrement : une écriture vue remet aussi à zéro.
        std::fs::write(session.chemin(), b"version 2 enregistree").expect("enregistrement");
        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::Enregistre));
        assert!(!session.est_ferme());

        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
        assert_eq!(session.controler(false), Ok(Controle::EnCours));
        banc.horloge.avancer(10);
        assert_eq!(
            session.controler(false),
            Ok(Controle::Ferme),
            "la libération durable, elle seule, termine la session"
        );

        banc.nettoyer();
    }

    #[test]
    fn le_balayage_ne_purge_pas_un_document_jamais_ouvert() {
        let banc = Banc::nouveau("balayage", b"version 1");
        let session = banc.session();

        let jamais_ouvert = banc.emplacements.dossier_travail(7);
        std::fs::create_dir_all(&jamais_ouvert).expect("dossier");
        let nom = "Essai connecteur.docx";
        std::fs::write(jamais_ouvert.join(nom), b"version 1").expect("document");
        ecrire_etat(
            &jamais_ouvert,
            &EtatLocal {
                document: 7,
                nom: nom.to_string(),
                empreinte: "0".repeat(64),
                version: 1,
                ouvert_le_ms: 0,
                edition_vue: false,
            },
        )
        .expect("état local");

        session.purger_orphelins();
        assert!(
            jamais_ouvert.join(nom).is_file(),
            "aucune application n’a tenu ce fichier : le balayage le conserve"
        );

        // Contrôle de l'autre sens : une session interrompue après édition reste balayée.
        let edite = banc.emplacements.dossier_travail(8);
        std::fs::create_dir_all(&edite).expect("dossier");
        std::fs::write(edite.join(nom), b"version 1").expect("document");
        ecrire_etat(
            &edite,
            &EtatLocal {
                document: 8,
                nom: nom.to_string(),
                empreinte: "0".repeat(64),
                version: 1,
                ouvert_le_ms: 0,
                edition_vue: true,
            },
        )
        .expect("état local");

        session.purger_orphelins();
        assert!(
            !edite.join(nom).is_file(),
            "une session interrompue après édition est balayée"
        );

        banc.nettoyer();
    }
}
