//! File d'envoi persistante : rien n'est perdu hors ligne, rien n'est écrasé.
//!
//! Règles reprises de l'agent C# de référence (`agent-poste`), qui fait déjà le travail :
//! - un contenu n'entre en file qu'une fois **stable**, et toujours sous forme d'**instantané** :
//!   le fichier ouvert par Word n'est jamais envoyé en cours d'écriture ;
//! - les entrées vivent sur disque (`Connecteur\file\<id>\`) : elles reprennent après une coupure
//!   réseau ou un redémarrage ;
//! - livraison dans l'**ordre** de mise en file ; après un envoi réussi, les entrées suivantes du
//!   même document reprennent la version rendue par le serveur (historique linéaire, pas de faux
//!   conflit) ;
//! - un **conflit** signalé par le serveur n'écrase rien : le contenu part en version parallèle ;
//! - l'instantané n'est effacé qu'**après** confirmation du serveur ;
//! - un refus **définitif** (400/401/403/404) n'est pas réessayé tout seul : il est nommé.

use crate::erreur::ErreurCli;
use crate::horloge::{HorlogePartagee, horodatage};
use crate::journal::{JournalPartage, Niveau};
use crate::serveur::ClientEdition;
use kdocs_core::empreinte::Empreinte;
use serde::{Deserialize, Serialize};
use std::collections::HashMap;
use std::io::Read;
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::time::Duration;

/// Nom du fichier d'entrée dans son dossier.
const NOM_ENTREE: &str = "entree.json";
/// Nombre maximal de tentatives avant plafonnement du retard.
const TENTATIVES_PLAFOND: u32 = 8;
/// Retard maximal entre deux essais d'envoi.
const RETARD_MAX_MS: u64 = 300_000;

/// Ce qu'il advient d'un enregistrement proposé à la file.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum MiseEnFile {
    /// Entrée écrite sous cet identifiant.
    MiseEnFile(String),
    /// Contenu identique à la dernière version connue : aucune version, compteur « zéro delta ».
    ZeroDelta,
    /// Le fichier n'est jamais devenu stable : rien de perdu, la prochaine sauvegarde repartira.
    JamaisStable,
}

/// Issue d'un essai d'envoi, pour que l'appelant mette à jour l'état du document.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ResultatEnvoi {
    pub document: u32,
    pub livre: bool,
    pub conflit: bool,
    pub version: u32,
    pub message: Option<String>,
}

/// Une entrée de file telle qu'elle est écrite sur disque.
#[derive(Clone, Debug, Serialize, Deserialize, PartialEq, Eq)]
pub struct Entree {
    pub id: String,
    pub document: u32,
    /// Nom d'origine : l'extension décide du type côté serveur, il faut la garder.
    pub nom_fichier: String,
    pub empreinte: String,
    pub version_base: u32,
    pub cree_le_ms: u64,
    pub tentatives: u32,
    pub prochaine_tentative_ms: u64,
    pub refuse_definitif: bool,
    #[serde(default)]
    pub derniere_erreur: Option<String>,
}

impl Entree {
    pub fn dossier(&self, racine: &Path) -> PathBuf {
        racine.join(&self.id)
    }

    pub fn instantane(&self, racine: &Path) -> PathBuf {
        self.dossier(racine).join(&self.nom_fichier)
    }
}

/// File d'envoi d'un poste.
pub struct GestionnaireFileEnvoi {
    racine: PathBuf,
    client: Arc<dyn ClientEdition>,
    journal: JournalPartage,
    horloge: HorlogePartagee,
    delai_max_stabilite: Duration,
    intervalle_stabilite: Duration,
}

impl GestionnaireFileEnvoi {
    pub fn nouveau(
        racine: impl Into<PathBuf>,
        client: Arc<dyn ClientEdition>,
        journal: JournalPartage,
        horloge: HorlogePartagee,
    ) -> Self {
        Self {
            racine: racine.into(),
            client,
            journal,
            horloge,
            delai_max_stabilite: Duration::from_secs(20),
            intervalle_stabilite: Duration::from_millis(400),
        }
    }

    /// Réglages de stabilité, pour que le banc n'attende pas vingt secondes.
    pub fn avec_stabilite(mut self, delai_max: Duration, intervalle: Duration) -> Self {
        self.delai_max_stabilite = delai_max;
        self.intervalle_stabilite = intervalle;
        self
    }

    pub fn racine(&self) -> &Path {
        &self.racine
    }

    /// Entrées présentes, dans l'ordre de livraison (création puis identifiant).
    pub fn entrees(&self) -> Vec<Entree> {
        let mut entrees = Vec::new();
        let lecture = match std::fs::read_dir(&self.racine) {
            Ok(lecture) => lecture,
            Err(erreur) if erreur.kind() == std::io::ErrorKind::NotFound => return entrees,
            Err(erreur) => {
                self.journal.noter(
                    Niveau::Erreur,
                    "file d’envoi",
                    &format!("la file {} est illisible : {erreur}", self.racine.display()),
                );
                return entrees;
            }
        };
        for entree in lecture.flatten() {
            let chemin = entree.path().join(NOM_ENTREE);
            let Ok(contenu) = std::fs::read_to_string(&chemin) else {
                continue;
            };
            match serde_json::from_str::<Entree>(&contenu) {
                Ok(entree) => entrees.push(entree),
                Err(erreur) => self.journal.noter(
                    Niveau::Avertissement,
                    "file d’envoi",
                    &format!("entrée {} illisible : {erreur}", chemin.display()),
                ),
            }
        }
        entrees.sort_by(|gauche, droite| {
            (gauche.cree_le_ms, &gauche.id).cmp(&(droite.cree_le_ms, &droite.id))
        });

        entrees
    }

    /// Nombre d'entrées encore à livrer, refus définitifs compris (une donnée refusée n'est jamais
    /// perdue : elle reste sur disque jusqu'à ce qu'un humain tranche).
    pub fn en_attente(&self) -> usize {
        self.entrees().len()
    }

    /// Y a-t-il un envoi en attente pour ce document ?
    pub fn en_attente_pour(&self, document: u32) -> bool {
        self.compter_pour(document) > 0
    }

    /// Nombre d'envois en attente pour ce document (refus définitifs compris).
    pub fn compter_pour(&self, document: u32) -> usize {
        self.entrees()
            .iter()
            .filter(|entree| entree.document == document)
            .count()
    }

    /// Fige un contenu stable en instantané et l'inscrit dans la file.
    ///
    /// `derniere_empreinte` est celle de la dernière version connue (serveur ou file) : un contenu
    /// identique n'entre pas en file, c'est le « zéro delta » de la décision du 10.12.
    pub fn mettre_en_file(
        &self,
        document: u32,
        chemin_travail: &Path,
        nom_fichier: &str,
        version_base: u32,
        derniere_empreinte: Option<&str>,
    ) -> Result<MiseEnFile, ErreurCli> {
        if !attend_stable(
            chemin_travail,
            self.delai_max_stabilite,
            self.intervalle_stabilite,
        ) {
            self.journal.noter(
                Niveau::Avertissement,
                "file d’envoi",
                &format!(
                    "fichier jamais stable, mise en file reportée : {}",
                    nom_fichier
                ),
            );
            return Ok(MiseEnFile::JamaisStable);
        }

        let empreinte = empreinte_fichier(chemin_travail)?;
        if derniere_empreinte.is_some_and(|connue| connue.eq_ignore_ascii_case(empreinte.as_str()))
        {
            self.journal.noter(
                Niveau::Info,
                "file d’envoi",
                &format!(
                    "document {document} : zéro delta (contenu identique à la version connue)"
                ),
            );
            return Ok(MiseEnFile::ZeroDelta);
        }
        if self
            .entrees()
            .iter()
            .any(|entree| entree.document == document && entree.empreinte == empreinte.as_str())
        {
            self.journal.noter(
                Niveau::Info,
                "file d’envoi",
                &format!("document {document} : zéro delta (même contenu déjà en file)"),
            );
            return Ok(MiseEnFile::ZeroDelta);
        }

        let id = self.prochain_identifiant();
        let entree = Entree {
            id: id.clone(),
            document,
            nom_fichier: nom_fichier.to_string(),
            empreinte: empreinte.as_str().to_string(),
            version_base,
            cree_le_ms: self.horloge.millis(),
            tentatives: 0,
            prochaine_tentative_ms: 0,
            refuse_definitif: false,
            derniere_erreur: None,
        };
        let dossier = entree.dossier(&self.racine);
        std::fs::create_dir_all(&dossier).map_err(|erreur| {
            ErreurCli::File(format!(
                "le dossier d’entrée {} est inaccessible : {erreur}",
                dossier.display()
            ))
        })?;
        copier_image(chemin_travail, &entree.instantane(&self.racine)).map_err(|erreur| {
            ErreurCli::File(format!(
                "l’instantané de {} n’a pas pu être écrit : {erreur}",
                nom_fichier
            ))
        })?;
        self.enregistrer(&entree)?;
        self.journal.noter(
            Niveau::Info,
            "file d’envoi",
            &format!(
                "document {document} mis en file (base v{version_base}, {}, {})",
                empreinte.as_str().get(..12).unwrap_or(empreinte.as_str()),
                nom_fichier
            ),
        );

        Ok(MiseEnFile::MiseEnFile(id))
    }

    /// Traite les entrées dues, dans l'ordre, et rend une issue par entrée examinée.
    pub fn traiter(&self) -> Vec<ResultatEnvoi> {
        let mut resultats = Vec::new();
        let mut versions: HashMap<u32, u32> = HashMap::new();
        let maintenant = self.horloge.millis();

        for mut entree in self.entrees() {
            if entree.refuse_definitif {
                continue;
            }
            let instantane = entree.instantane(&self.racine);
            if !instantane.is_file() {
                // L'instantané a disparu : il n'y a plus rien à envoyer, la comptabilité suit.
                self.journal.noter(
                    Niveau::Avertissement,
                    "file d’envoi",
                    &format!(
                        "document {} : instantané absent, entrée retirée",
                        entree.document
                    ),
                );
                self.retirer(&entree);
                continue;
            }
            if entree.prochaine_tentative_ms > maintenant {
                continue;
            }

            let version_base = versions
                .get(&entree.document)
                .copied()
                .unwrap_or(entree.version_base);
            entree.version_base = version_base;

            match self.client.deposer_version(
                entree.document,
                &instantane,
                &entree.nom_fichier,
                version_base,
                "Enregistré depuis le poste",
            ) {
                Ok(depot) => {
                    if depot.version > 0 {
                        versions.insert(entree.document, depot.version);
                    }
                    // Confirmation reçue : l'instantané ne sert plus à rien.
                    self.retirer(&entree);
                    let message = message_de_depot(&depot, version_base);
                    self.journal.noter(
                        Niveau::Info,
                        "file d’envoi",
                        &format!(
                            "document {} livré en version {}{}",
                            entree.document,
                            depot.version,
                            if depot.conflit {
                                " (conflit signalé, rien d’écrasé)"
                            } else {
                                ""
                            }
                        ),
                    );
                    resultats.push(ResultatEnvoi {
                        document: entree.document,
                        livre: true,
                        conflit: depot.conflit,
                        version: depot.version,
                        message,
                    });
                }
                Err(erreur) if erreur.refus_definitif() => {
                    entree.refuse_definitif = true;
                    entree.derniere_erreur = Some(erreur.cause.clone());
                    self.garder(&entree);
                    self.journal.noter(
                        Niveau::Erreur,
                        "file d’envoi",
                        &format!("document {} refusé : {erreur}", entree.document),
                    );
                    resultats.push(ResultatEnvoi {
                        document: entree.document,
                        livre: false,
                        conflit: false,
                        version: 0,
                        message: Some(erreur.cause),
                    });
                }
                Err(erreur) => {
                    entree.tentatives = entree.tentatives.saturating_add(1);
                    entree.prochaine_tentative_ms =
                        maintenant.saturating_add(retard_ms(entree.tentatives));
                    entree.derniere_erreur = Some(erreur.cause.clone());
                    self.garder(&entree);
                    self.journal.noter(
                        Niveau::Avertissement,
                        "file d’envoi",
                        &format!(
                            "document {} non livré (essai {}, nouvel essai à {}) : {erreur}",
                            entree.document,
                            entree.tentatives,
                            horodatage(entree.prochaine_tentative_ms)
                        ),
                    );
                    resultats.push(ResultatEnvoi {
                        document: entree.document,
                        livre: false,
                        conflit: false,
                        version: 0,
                        message: Some(erreur.to_string()),
                    });
                }
            }
        }

        resultats
    }

    fn enregistrer(&self, entree: &Entree) -> Result<(), ErreurCli> {
        let dossier = entree.dossier(&self.racine);
        std::fs::create_dir_all(&dossier)
            .map_err(|erreur| ErreurCli::File(format!("{} : {erreur}", dossier.display())))?;
        let chemin = dossier.join(NOM_ENTREE);
        let contenu = serde_json::to_vec_pretty(entree)
            .map_err(|erreur| ErreurCli::File(format!("entrée non sérialisable : {erreur}")))?;
        let temporaire = dossier.join(format!("{NOM_ENTREE}.tmp"));
        std::fs::write(&temporaire, contenu)
            .map_err(|erreur| ErreurCli::File(format!("{} : {erreur}", temporaire.display())))?;
        std::fs::rename(&temporaire, &chemin)
            .map_err(|erreur| ErreurCli::File(format!("{} : {erreur}", chemin.display())))
    }

    /// Persiste l'état d'une entrée sans jamais interrompre le traitement de la file : un disque
    /// plein est nommé au journal, les autres entrées sont quand même tentées.
    fn garder(&self, entree: &Entree) {
        if let Err(erreur) = self.enregistrer(entree) {
            self.journal.noter(
                Niveau::Erreur,
                "file d’envoi",
                &format!(
                    "l’état de l’entrée {} n’a pas pu être écrit : {erreur}",
                    entree.id
                ),
            );
        }
    }

    /// Retire une entrée confirmée : instantané puis dossier. Jamais avant la confirmation.
    fn retirer(&self, entree: &Entree) {
        let dossier = entree.dossier(&self.racine);
        if let Err(erreur) = std::fs::remove_dir_all(&dossier) {
            self.journal.noter(
                Niveau::Avertissement,
                "file d’envoi",
                &format!(
                    "entrée {} non nettoyée ({} : {erreur})",
                    entree.id,
                    dossier.display()
                ),
            );
        }
    }

    /// Identifiant trié comme le temps : `<millis sur 13 chiffres>-<compteur sur 6>`.
    fn prochain_identifiant(&self) -> String {
        let millis = self.horloge.millis();
        let prefixe = format!("{millis:013}-");
        let mut compteur = 0u32;
        if let Ok(lecture) = std::fs::read_dir(&self.racine) {
            for entree in lecture.flatten() {
                let nom = entree.file_name();
                let Some(nom) = nom.to_str() else { continue };
                if let Some(reste) = nom.strip_prefix(&prefixe)
                    && let Ok(valeur) = reste.parse::<u32>()
                {
                    compteur = compteur.max(valeur.saturating_add(1));
                }
            }
        }

        format!("{prefixe}{compteur:06}")
    }
}

/// Message lisible d'un dépôt : le conflit et le doublon sont nommés, jamais tus.
fn message_de_depot(depot: &crate::serveur::Depot, version_base: u32) -> Option<String> {
    if depot.conflit {
        return Some(format!(
            "version parallèle : contenu conservé (base v{version_base}, dernière v{}, nouvelle v{})",
            depot.version_avant, depot.version
        ));
    }
    if depot.deja {
        return Some(format!(
            "contenu déjà connu du serveur : version {} confirmée sans doublon",
            depot.version
        ));
    }

    None
}

/// Retard exponentiel entre deux essais, plafonné : 2 s, 4 s, 8 s… 300 s.
pub fn retard_ms(tentatives: u32) -> u64 {
    let exposant = tentatives.min(TENTATIVES_PLAFOND);
    let secondes = 1u64.checked_shl(exposant).unwrap_or(RETARD_MAX_MS / 1_000);

    secondes.saturating_mul(1_000).min(RETARD_MAX_MS)
}

/// Nombre d'entrées présentes dans une file, sans joindre le serveur (désinstallation, diagnostic).
pub fn compter_entrees(racine: &Path) -> usize {
    let Ok(lecture) = std::fs::read_dir(racine) else {
        return 0;
    };

    lecture
        .flatten()
        .filter(|entree| entree.path().join(NOM_ENTREE).is_file())
        .count()
}

/// Attend que la taille et la date de modification ne bougent plus.
///
/// Word écrit son document en plusieurs passes ; envoyer pendant l'écriture donnerait une image
/// tronquée. Une lecture partagée de l'image stable, elle, est toujours possible.
pub fn attend_stable(chemin: &Path, delai_max: Duration, intervalle: Duration) -> bool {
    let debut = std::time::Instant::now();
    let mut precedent = signature(chemin);
    loop {
        if precedent.is_none() {
            if debut.elapsed() >= delai_max {
                return false;
            }
            std::thread::sleep(intervalle);
            precedent = signature(chemin);
            continue;
        }
        if debut.elapsed() >= delai_max {
            return precedent == signature(chemin);
        }
        std::thread::sleep(intervalle);
        let courant = signature(chemin);
        if courant.is_none() {
            return false;
        }
        if courant == precedent {
            return true;
        }
        precedent = courant;
    }
}

/// Signature bon marché d'un fichier : longueur et date de modification.
fn signature(chemin: &Path) -> Option<(u64, Option<std::time::SystemTime>)> {
    std::fs::metadata(chemin)
        .ok()
        .map(|meta| (meta.len(), meta.modified().ok()))
}

/// Empreinte SHA-256 d'un fichier, règle du socle (jamais réimplémentée ici).
pub fn empreinte_fichier(chemin: &Path) -> Result<Empreinte, ErreurCli> {
    Empreinte::calculer_fichier(chemin).map_err(|erreur| {
        ErreurCli::Fichier(format!("empreinte de {} : {erreur}", chemin.display()))
    })
}

/// Copie en lecture partagée : Word garde son verrou d'écriture, on ne demande jamais l'exclusivité.
pub fn copier_image(source: &Path, destination: &Path) -> std::io::Result<u64> {
    let mut entree = std::fs::File::open(source)?;
    let mut sortie = std::fs::File::create(destination)?;
    let mut tampon = vec![0u8; 64 * 1024];
    let mut total = 0u64;
    loop {
        let lus = match entree.read(&mut tampon) {
            Ok(0) => break,
            Ok(lus) => lus,
            Err(erreur) if erreur.kind() == std::io::ErrorKind::Interrupted => continue,
            Err(erreur) => return Err(erreur),
        };
        std::io::Write::write_all(&mut sortie, &tampon[..lus])?;
        total += u64::try_from(lus).unwrap_or(0);
    }

    Ok(total)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::horloge::Horloge;
    use crate::journal::JournalMemoire;
    use std::sync::Mutex;

    /// Client de banc : rend ce que le test a décidé, et note les appels.
    struct ClientDeBanc {
        reponses: Mutex<Vec<Result<Depot, ErreurServeur>>>,
        appels: Mutex<Vec<(u32, u32, String)>>,
    }

    impl ClientDeBanc {
        fn nouveau(reponses: Vec<Result<Depot, ErreurServeur>>) -> Arc<Self> {
            Arc::new(Self {
                reponses: Mutex::new(reponses),
                appels: Mutex::new(Vec::new()),
            })
        }

        fn appels(&self) -> Vec<(u32, u32, String)> {
            self.appels
                .lock()
                .map(|appels| appels.clone())
                .unwrap_or_default()
        }
    }

    impl ClientEdition for ClientDeBanc {
        fn appairer(
            &self,
            _code: &str,
            _verification: &str,
            _poste: &str,
        ) -> Result<crate::serveur::Appairage, ErreurServeur> {
            Err(ErreurServeur::nouveau(None, "non utilisé"))
        }

        fn document(&self, document: u32) -> Result<crate::serveur::EtatDocument, ErreurServeur> {
            Err(ErreurServeur::nouveau(
                Some(404),
                format!("document {document}"),
            ))
        }

        fn telecharger(
            &self,
            _document: u32,
            _destination: &Path,
        ) -> Result<crate::serveur::Telechargement, ErreurServeur> {
            Err(ErreurServeur::nouveau(None, "non utilisé"))
        }

        fn deposer_version(
            &self,
            document: u32,
            instantane: &Path,
            nom_fichier: &str,
            version_base: u32,
            _commentaire: &str,
        ) -> Result<Depot, ErreurServeur> {
            if let Ok(mut appels) = self.appels.lock() {
                appels.push((document, version_base, nom_fichier.to_string()));
            }
            assert!(
                instantane.is_file(),
                "l’instantané doit exister au moment de l’envoi"
            );
            let mut reponses = self.reponses.lock().expect("réponses de banc");
            if reponses.is_empty() {
                return Err(ErreurServeur::nouveau(None, "plus de réponse de banc"));
            }
            reponses.remove(0)
        }

        fn signaler(&self, _document: u32, _geste: Geste) -> Result<(), ErreurServeur> {
            Ok(())
        }
    }

    use crate::serveur::{Depot, ErreurServeur, Geste};

    /// Horloge de banc : avance à la demande, pour rejouer un retard sans attendre.
    struct HorlogeDeBanc(std::sync::atomic::AtomicU64);

    impl Horloge for HorlogeDeBanc {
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

    fn depot(version: u32, conflit: bool) -> Result<Depot, ErreurServeur> {
        Ok(Depot {
            version,
            empreinte: "a".repeat(64),
            conflit,
            version_base: version.saturating_sub(1),
            version_avant: version.saturating_sub(1),
            deja: false,
        })
    }

    struct Banc {
        racine: PathBuf,
        travail: PathBuf,
        journal: Arc<JournalMemoire>,
        horloge: Arc<HorlogeDeBanc>,
    }

    impl Banc {
        fn nouveau(nom: &str) -> Self {
            let racine = std::env::temp_dir().join(format!("kdocs-test-file-{nom}"));
            let _ = std::fs::remove_dir_all(&racine);
            let travail = racine.join("travail");
            std::fs::create_dir_all(&travail).expect("dossier de travail");
            Self {
                racine: racine.join("file"),
                travail,
                journal: Arc::new(JournalMemoire::default()),
                horloge: Arc::new(HorlogeDeBanc(std::sync::atomic::AtomicU64::new(
                    1_700_000_000_000,
                ))),
            }
        }

        fn gestionnaire(&self, client: Arc<dyn ClientEdition>) -> GestionnaireFileEnvoi {
            GestionnaireFileEnvoi::nouveau(
                &self.racine,
                client,
                self.journal.clone(),
                self.horloge.clone(),
            )
            .avec_stabilite(Duration::from_secs(2), Duration::from_millis(20))
        }
    }

    fn ecrire(chemin: &Path, contenu: &[u8]) {
        std::fs::write(chemin, contenu).expect("écriture du document de test");
    }

    #[test]
    fn un_enregistrement_entre_en_file_puis_est_livre() {
        let banc = Banc::nouveau("livre");
        let client = ClientDeBanc::nouveau(vec![depot(3, false)]);
        let file = banc.gestionnaire(client.clone());
        let document = banc.travail.join("note.docx");
        ecrire(&document, b"version 3");

        let mise = file
            .mettre_en_file(42, &document, "note.docx", 2, Some(&"b".repeat(64)))
            .expect("mise en file");
        assert!(matches!(mise, MiseEnFile::MiseEnFile(_)));
        assert_eq!(file.en_attente(), 1);

        let resultats = file.traiter();
        assert_eq!(resultats.len(), 1);
        assert!(resultats[0].livre);
        assert_eq!(resultats[0].version, 3);
        assert_eq!(client.appels(), vec![(42, 2, "note.docx".to_string())]);
        assert_eq!(file.en_attente(), 0, "l’entrée confirmée sort de la file");

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }

    #[test]
    fn un_contenu_identique_est_zero_delta_et_n_entre_pas_en_file() {
        let banc = Banc::nouveau("zero");
        let client = ClientDeBanc::nouveau(vec![]);
        let file = banc.gestionnaire(client);
        let document = banc.travail.join("note.docx");
        ecrire(&document, b"meme contenu");
        let empreinte = Empreinte::calculer(b"meme contenu");

        let mise = file
            .mettre_en_file(7, &document, "note.docx", 1, Some(empreinte.as_str()))
            .expect("décision");
        assert_eq!(mise, MiseEnFile::ZeroDelta);
        assert_eq!(file.en_attente(), 0);
        assert!(banc.journal.contient("zéro delta"));

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }

    #[test]
    fn un_conflit_est_signale_et_rien_n_est_perdu() {
        let banc = Banc::nouveau("conflit");
        let client = ClientDeBanc::nouveau(vec![depot(9, true)]);
        let file = banc.gestionnaire(client);
        let document = banc.travail.join("note.docx");
        ecrire(&document, b"mon travail");

        file.mettre_en_file(11, &document, "note.docx", 4, None)
            .expect("mise en file");
        let resultats = file.traiter();

        assert!(resultats[0].livre);
        assert!(resultats[0].conflit);
        assert!(
            resultats[0]
                .message
                .as_deref()
                .is_some_and(|message| message.contains("version parallèle"))
        );
        assert_eq!(file.en_attente(), 0);

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }

    #[test]
    fn hors_ligne_rien_n_est_perdu_et_le_renvoi_garde_l_ordre() {
        let banc = Banc::nouveau("hors-ligne");
        let document = banc.travail.join("note.docx");
        ecrire(&document, b"premier");

        // Serveur injoignable : deux enregistrements s'empilent.
        let injoignable = ClientDeBanc::nouveau(vec![
            Err(ErreurServeur::nouveau(None, "réseau coupé")),
            Err(ErreurServeur::nouveau(None, "réseau coupé")),
        ]);
        let file = banc.gestionnaire(injoignable);
        file.mettre_en_file(5, &document, "note.docx", 1, None)
            .expect("première sauvegarde");
        ecrire(&document, b"premier puis deuxieme");
        file.mettre_en_file(5, &document, "note.docx", 1, None)
            .expect("seconde sauvegarde");

        let essais = file.traiter();
        assert_eq!(
            essais.len(),
            2,
            "les deux entrées sont tentées dans l’ordre"
        );
        assert!(essais.iter().all(|essai| !essai.livre));
        assert_eq!(file.en_attente(), 2, "rien n’est perdu hors ligne");

        // Retour du réseau : la file reprend, et la seconde entrée part sur la version rendue.
        // Le retard exponentiel est déjà posé : le temps avance comme entre deux passages.
        banc.horloge.avancer(60_000);
        let revenu = ClientDeBanc::nouveau(vec![depot(2, false), depot(3, false)]);
        let file = banc.gestionnaire(revenu.clone());
        let resultats = file.traiter();

        assert_eq!(resultats.len(), 2);
        assert!(resultats.iter().all(|resultat| resultat.livre));
        assert_eq!(file.en_attente(), 0);
        assert_eq!(
            revenu.appels(),
            vec![
                (5, 1, "note.docx".to_string()),
                (5, 2, "note.docx".to_string())
            ],
            "la seconde entrée reprend la version rendue par le serveur"
        );

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }

    #[test]
    fn un_refus_definitif_est_nomme_et_n_est_pas_retente() {
        let banc = Banc::nouveau("refus");
        let client = ClientDeBanc::nouveau(vec![Err(ErreurServeur::nouveau(
            Some(403),
            "droit modifier insuffisant sur le document 8",
        ))]);
        let file = banc.gestionnaire(client.clone());
        let document = banc.travail.join("note.docx");
        ecrire(&document, b"travail refuse");

        file.mettre_en_file(8, &document, "note.docx", 1, None)
            .expect("mise en file");
        let resultats = file.traiter();
        assert!(!resultats[0].livre);
        assert!(
            resultats[0]
                .message
                .as_deref()
                .is_some_and(|message| message.contains("droit modifier"))
        );
        assert_eq!(
            file.en_attente(),
            1,
            "la donnée reste sur disque, jamais détruite"
        );
        assert!(banc.journal.contient("refusé"));

        // Un second passage ne réessaie pas et n'appelle pas le serveur.
        file.traiter();
        assert_eq!(client.appels().len(), 1);

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }

    #[test]
    fn une_panne_reseau_est_retentee_avec_un_retard_croissant() {
        let banc = Banc::nouveau("retard");
        let client = ClientDeBanc::nouveau(vec![
            Err(ErreurServeur::nouveau(Some(500), "panne")),
            Err(ErreurServeur::nouveau(Some(500), "panne")),
        ]);
        let file = banc.gestionnaire(client);
        let document = banc.travail.join("note.docx");
        ecrire(&document, b"travail");
        file.mettre_en_file(3, &document, "note.docx", 1, None)
            .expect("mise en file");

        file.traiter();
        let apres_premier = file.entrees();
        assert_eq!(apres_premier[0].tentatives, 1);
        assert!(apres_premier[0].prochaine_tentative_ms > 0);

        // Trop tôt : le second passage ne doit pas marteler le serveur.
        assert!(file.traiter().is_empty());

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }

    #[test]
    fn le_retard_est_plafonne() {
        assert_eq!(retard_ms(1), 2_000);
        assert_eq!(retard_ms(2), 4_000);
        assert_eq!(retard_ms(8), 256_000);
        assert_eq!(retard_ms(20), 256_000);
    }

    #[test]
    fn un_fichier_jamais_stable_n_est_pas_mis_en_file() {
        let banc = Banc::nouveau("instable");
        let client = ClientDeBanc::nouveau(vec![]);
        let file = banc.gestionnaire(client);
        let fantome = banc.travail.join("jamais-ecrit.docx");

        let mise = file
            .mettre_en_file(1, &fantome, "jamais-ecrit.docx", 1, None)
            .expect("décision");
        assert_eq!(mise, MiseEnFile::JamaisStable);
        assert_eq!(file.en_attente(), 0);
        assert!(banc.journal.contient("jamais stable"));

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }

    #[test]
    fn la_file_survit_a_un_redemarrage() {
        let banc = Banc::nouveau("redemarrage");
        let document = banc.travail.join("note.docx");
        ecrire(&document, b"travail a reprendre");
        {
            let client = ClientDeBanc::nouveau(vec![Err(ErreurServeur::nouveau(None, "coupé"))]);
            let file = banc.gestionnaire(client);
            file.mettre_en_file(21, &document, "note.docx", 4, None)
                .expect("mise en file");
            file.traiter();
        }

        // Nouveau processus : les entrées sont relues du disque, dans l'ordre.
        banc.horloge.avancer(60_000);
        let client = ClientDeBanc::nouveau(vec![depot(5, false)]);
        let file = banc.gestionnaire(client.clone());
        assert_eq!(file.en_attente(), 1);
        assert!(file.en_attente_pour(21));
        let resultats = file.traiter();
        assert!(resultats[0].livre);
        assert_eq!(client.appels(), vec![(21, 4, "note.docx".to_string())]);

        let _ = std::fs::remove_dir_all(banc.racine.parent().unwrap_or(&banc.racine));
    }
}
