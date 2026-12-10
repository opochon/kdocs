//! Installation et désinstallation : petites, sans droits administrateur, sans jamais toucher au
//! travail de l'utilisateur.
//!
//! `installer` copie le programme dans `%LOCALAPPDATA%\K-Docs\Connecteur`, inscrit `kdocs://` sous
//! `HKCU\Software\Classes\kdocs`, échange le code d'appairage contre un jeton et le scelle par DPAPI.
//! `desinstaller` retire le programme, le protocole et le jeton ; il **ne supprime ni les documents
//! de travail ni la file d'envoi** — une file non vide fait échouer la désinstallation, avec sa
//! cause, plutôt que de perdre le travail de quelqu'un.

use crate::emplacements::Emplacements;
use crate::erreur::ErreurCli;
use crate::horloge::HorlogePartagee;
use crate::jeton::{CoffreJeton, Scelleur};
use crate::journal::{JournalPartage, Niveau};
use crate::registre::{self, Registre};
use crate::serveur::{ClientEdition, ClientHttp};
use serde::{Deserialize, Serialize};
use std::path::PathBuf;

/// Réglages de l'installation, tels que la commande les reçoit.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Options {
    pub serveur: String,
    pub code: String,
    pub verification: String,
    pub poste: Option<String>,
}

/// Ce qui est écrit dans `config.json` : aucune donnée secrète.
#[derive(Clone, Debug, Serialize, Deserialize, PartialEq, Eq)]
pub struct Configuration {
    pub serveur: String,
    pub poste: String,
    pub compte: String,
    pub ged_nom: String,
    pub installe_le_ms: u64,
}

impl Configuration {
    pub fn charger(chemin: &std::path::Path) -> Result<Option<Self>, ErreurCli> {
        let contenu = match std::fs::read_to_string(chemin) {
            Ok(contenu) => contenu,
            Err(erreur) if erreur.kind() == std::io::ErrorKind::NotFound => return Ok(None),
            Err(erreur) => {
                return Err(ErreurCli::Configuration(format!(
                    "{} est illisible : {erreur}",
                    chemin.display()
                )));
            }
        };
        let configuration = serde_json::from_str(&contenu).map_err(|erreur| {
            ErreurCli::Configuration(format!("{} est invalide : {erreur}", chemin.display()))
        })?;

        Ok(Some(configuration))
    }

    pub fn enregistrer(&self, chemin: &std::path::Path) -> Result<(), ErreurCli> {
        let contenu = serde_json::to_vec_pretty(self).map_err(|erreur| {
            ErreurCli::Configuration(format!("configuration non sérialisable : {erreur}"))
        })?;
        std::fs::write(chemin, contenu)
            .map_err(|erreur| ErreurCli::Configuration(format!("{} : {erreur}", chemin.display())))
    }
}

/// Dépendances de l'installation, réunies pour que le banc n'ait rien à simuler du système.
pub struct Moyens {
    pub emplacements: Emplacements,
    pub registre: Box<dyn Registre>,
    pub scelleur: Box<dyn Scelleur>,
    pub journal: JournalPartage,
    pub horloge: HorlogePartagee,
    pub chemin_programme_courant: PathBuf,
}

/// La commande affichée à l'utilisateur (elle contient le code, jamais le jeton).
pub fn commande(options: &Options) -> String {
    let mut commande = format!(
        "kdocs-connecteur.exe installer --serveur \"{}\" --code \"{}\" --verification \"{}\"",
        options.serveur.trim().trim_end_matches('/'),
        options.code.trim(),
        options.verification.trim()
    );
    if let Some(poste) = options.poste.as_deref().map(str::trim)
        && !poste.is_empty()
    {
        commande.push_str(&format!(" --poste \"{poste}\""));
    }

    commande
}

/// Installe le poste. Rend le message à afficher (jamais de secret dedans).
pub fn installer(
    moyens: &Moyens,
    client: &dyn ClientEdition,
    options: &Options,
) -> Result<String, ErreurCli> {
    let serveur = options.serveur.trim().trim_end_matches('/').to_string();
    if serveur.is_empty() {
        return Err(ErreurCli::Usage(
            "--serveur est requis (adresse de l’instance K-GED)".to_string(),
        ));
    }
    if options.code.trim().is_empty() {
        return Err(ErreurCli::Usage(
            "--code est requis (code d’appairage affiché dans Réglages › Appareils)".to_string(),
        ));
    }
    if options.verification.trim().is_empty() {
        return Err(ErreurCli::Usage(
            "--verification est requis (code de vérification affiché à l’écran)".to_string(),
        ));
    }
    let poste = options
        .poste
        .as_deref()
        .map(str::trim)
        .filter(|poste| !poste.is_empty())
        .map(str::to_string)
        .unwrap_or_else(crate::plateforme::nom_du_poste);

    moyens.emplacements.assurer()?;

    // 1. Appairage : sans jeton valide, une installation ne servirait à rien.
    let appairage = client
        .appairer(&options.code, &options.verification, &poste)
        .map_err(|erreur| ErreurCli::Serveur(erreur.to_string()))?;
    moyens.journal.noter(
        Niveau::Info,
        "installation",
        &format!("appairé au compte {} sur « {poste} »", appairage.compte),
    );

    // 2. Jeton scellé par DPAPI, jamais en clair sur le disque.
    let coffre = CoffreJeton::nouveau(moyens.emplacements.jeton());
    coffre.enregistrer(&appairage.jeton, moyens.scelleur.as_ref())?;

    // 3. Configuration (serveur, poste, compte) : aucun secret.
    let configuration = Configuration {
        serveur: serveur.clone(),
        poste: poste.clone(),
        compte: appairage.compte.clone(),
        ged_nom: appairage.ged_nom.clone(),
        installe_le_ms: moyens.horloge.millis(),
    };
    configuration.enregistrer(&moyens.emplacements.configuration())?;

    // 4. Programme copié à demeure : le raccourci `kdocs://` doit survivre au dossier de
    //    téléchargement, que l'utilisateur videra.
    let programme = moyens.emplacements.programme();
    if !memes_chemins(&moyens.chemin_programme_courant, &programme) {
        std::fs::copy(&moyens.chemin_programme_courant, &programme).map_err(|erreur| {
            ErreurCli::Installation(format!(
                "le programme n’a pas pu être copié vers {} : {erreur}",
                programme.display()
            ))
        })?;
    }

    // 5. Protocole kdocs:// de l'utilisateur courant.
    registre::enregistrer(moyens.registre.as_ref(), &programme)?;

    moyens.journal.noter(
        Niveau::Info,
        "installation",
        &format!(
            "installé dans {} (serveur {serveur}, protocole kdocs:// inscrit)",
            moyens.emplacements.connecteur().display()
        ),
    );

    Ok(format!(
        "Connecteur K-Docs installé pour le compte {}.\n\
         Programme : {}\n\
         Serveur   : {serveur}\n\
         Protocole : kdocs:// inscrit pour cet utilisateur (aucun droit administrateur)\n\
         Journal   : {}",
        appairage.compte,
        programme.display(),
        moyens.emplacements.journal().display()
    ))
}

/// Désinstalle le poste : programme, protocole, jeton, configuration. Jamais le travail.
pub fn desinstaller(moyens: &Moyens) -> Result<String, ErreurCli> {
    // 1. Garde-fou : une file non vide est du travail qui n'est pas encore arrivé au serveur.
    let en_attente = crate::file_envoi::compter_entrees(&moyens.emplacements.file());
    if en_attente > 0 {
        return Err(ErreurCli::Installation(format!(
            "{en_attente} envoi(s) n’ont pas encore atteint le serveur ({}). \
             Ouvrez le document et laissez la file se vider, puis relancez la désinstallation : \
             rien n’est supprimé pour l’instant",
            moyens.emplacements.file().display()
        )));
    }

    registre::retirer(moyens.registre.as_ref())?;
    CoffreJeton::nouveau(moyens.emplacements.jeton()).effacer()?;
    match std::fs::remove_file(moyens.emplacements.configuration()) {
        Ok(()) => {}
        Err(erreur) if erreur.kind() == std::io::ErrorKind::NotFound => {}
        Err(erreur) => {
            return Err(ErreurCli::Installation(format!(
                "la configuration n’a pas pu être retirée : {erreur}"
            )));
        }
    }

    let programme = moyens.emplacements.programme();
    let mut suite = String::new();
    if memes_chemins(&moyens.chemin_programme_courant, &programme) {
        // Un exécutable en cours ne peut pas se supprimer lui-même : Windows le fera au
        // redémarrage, sans laisser de fichier orphelin.
        if crate::plateforme::supprimer_au_redemarrage(&programme) {
            suite =
                "\nLe programme sera retiré au prochain redémarrage (il est en cours d’exécution)."
                    .to_string();
        } else {
            suite = format!(
                "\nLe programme {} n’a pas pu être marqué pour suppression : retirez-le à la main.",
                programme.display()
            );
        }
    } else {
        match std::fs::remove_file(&programme) {
            Ok(()) => {}
            Err(erreur) if erreur.kind() == std::io::ErrorKind::NotFound => {}
            Err(erreur) => {
                return Err(ErreurCli::Installation(format!(
                    "le programme {} n’a pas pu être retiré : {erreur}",
                    programme.display()
                )));
            }
        }
    }

    moyens.journal.noter(
        Niveau::Info,
        "désinstallation",
        "protocole, jeton et configuration retirés ; documents de travail et copies conservés",
    );

    Ok(format!(
        "Connecteur K-Docs désinstallé.\n\
         Protocole kdocs:// retiré, jeton et configuration effacés.\n\
         Vos documents de travail et copies sont CONSERVÉS dans {}.\n\
         Journal gardé pour la trace : {}{suite}",
        moyens.emplacements.travail().display(),
        moyens.emplacements.journal().display()
    ))
}

fn memes_chemins(gauche: &std::path::Path, droite: &std::path::Path) -> bool {
    match (gauche.canonicalize(), droite.canonicalize()) {
        (Ok(gauche), Ok(droite)) => gauche == droite,
        _ => gauche == droite,
    }
}

/// Fabrique le client HTTP réel pour l'appairage (aucun jeton à ce stade).
pub fn client_pour_appairage(serveur: &str) -> Result<Box<dyn ClientEdition>, ErreurCli> {
    Ok(Box::new(ClientHttp::nouveau(serveur, "")?))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::emplacements::Emplacements;
    use crate::horloge::HorlogeSysteme;
    use crate::journal::JournalMemoire;
    use crate::registre::RegistreDeBanc;
    use crate::serveur::{Appairage, ErreurServeur};
    use std::sync::{Arc, Mutex};

    struct ClientAppairage {
        jeton: String,
        demandes: Mutex<Vec<(String, String, String)>>,
    }

    impl ClientEdition for ClientAppairage {
        fn appairer(
            &self,
            code: &str,
            verification: &str,
            poste: &str,
        ) -> Result<Appairage, ErreurServeur> {
            if let Ok(mut demandes) = self.demandes.lock() {
                demandes.push((
                    code.to_string(),
                    verification.to_string(),
                    poste.to_string(),
                ));
            }
            Ok(Appairage {
                jeton: self.jeton.clone(),
                compte: "utilisateur@exemple.test".to_string(),
                ged_nom: "K-GED".to_string(),
            })
        }

        fn document(&self, _document: u32) -> Result<crate::serveur::EtatDocument, ErreurServeur> {
            Err(ErreurServeur::nouveau(None, "non utilisé"))
        }

        fn telecharger(
            &self,
            _document: u32,
            _destination: &std::path::Path,
        ) -> Result<crate::serveur::Telechargement, ErreurServeur> {
            Err(ErreurServeur::nouveau(None, "non utilisé"))
        }

        fn deposer_version(
            &self,
            _document: u32,
            _instantane: &std::path::Path,
            _nom_fichier: &str,
            _version_base: u32,
            _commentaire: &str,
        ) -> Result<crate::serveur::Depot, ErreurServeur> {
            Err(ErreurServeur::nouveau(None, "non utilisé"))
        }

        fn signaler(
            &self,
            _document: u32,
            _geste: crate::serveur::Geste,
        ) -> Result<(), ErreurServeur> {
            Ok(())
        }
    }

    struct Banc {
        racine: PathBuf,
        emplacements: Emplacements,
        registre: Arc<RegistreDeBanc>,
        journal: Arc<JournalMemoire>,
        client: Arc<ClientAppairage>,
        courant: PathBuf,
    }

    impl Banc {
        fn nouveau(nom: &str) -> Self {
            let racine = std::env::temp_dir().join(format!("kdocs-test-installation-{nom}"));
            let _ = std::fs::remove_dir_all(&racine);
            std::fs::create_dir_all(&racine).expect("racine de banc");
            let courant = racine.join("telechargement").join("kdocs-connecteur.exe");
            std::fs::create_dir_all(courant.parent().expect("dossier")).expect("dossier");
            std::fs::write(&courant, b"binaire de test").expect("binaire");
            Self {
                emplacements: Emplacements::depuis_racine(racine.join("K-Docs")),
                racine,
                registre: Arc::new(RegistreDeBanc::default()),
                journal: Arc::new(JournalMemoire::default()),
                client: Arc::new(ClientAppairage {
                    jeton: "jeton-du-poste".to_string(),
                    demandes: Mutex::new(Vec::new()),
                }),
                courant,
            }
        }

        fn moyens(&self) -> Moyens {
            Moyens {
                emplacements: self.emplacements.clone(),
                registre: Box::new(RegistreDeBancPartage(self.registre.clone())),
                scelleur: Box::new(crate::jeton::ScelleurDeBanc { decalage: 0x11 }),
                journal: self.journal.clone(),
                horloge: Arc::new(HorlogeSysteme),
                chemin_programme_courant: self.courant.clone(),
            }
        }

        fn client(&self) -> ClientAppairagePartage {
            ClientAppairagePartage(self.client.clone())
        }

        fn options(&self) -> Options {
            Options {
                serveur: "https://ged.exemple.test/".to_string(),
                code: "CODE-UNIQUE".to_string(),
                verification: "K7M-4QX".to_string(),
                poste: Some("POSTE-03".to_string()),
            }
        }

        fn nettoyer(&self) {
            let _ = std::fs::remove_dir_all(&self.racine);
        }
    }

    /// Adaptateurs partagés : le banc garde la main sur les doublures pour les vérifier.
    struct RegistreDeBancPartage(Arc<RegistreDeBanc>);

    impl Registre for RegistreDeBancPartage {
        fn ecrire(&self, cle: &str, nom: &str, valeur: &str) -> Result<(), ErreurCli> {
            self.0.ecrire(cle, nom, valeur)
        }

        fn supprimer(&self, cle: &str) -> Result<(), ErreurCli> {
            self.0.supprimer(cle)
        }
    }

    struct ClientAppairagePartage(Arc<ClientAppairage>);

    impl ClientEdition for ClientAppairagePartage {
        fn appairer(
            &self,
            code: &str,
            verification: &str,
            poste: &str,
        ) -> Result<Appairage, ErreurServeur> {
            self.0.appairer(code, verification, poste)
        }

        fn document(&self, document: u32) -> Result<crate::serveur::EtatDocument, ErreurServeur> {
            self.0.document(document)
        }

        fn telecharger(
            &self,
            document: u32,
            destination: &std::path::Path,
        ) -> Result<crate::serveur::Telechargement, ErreurServeur> {
            self.0.telecharger(document, destination)
        }

        fn deposer_version(
            &self,
            document: u32,
            instantane: &std::path::Path,
            nom_fichier: &str,
            version_base: u32,
            commentaire: &str,
        ) -> Result<crate::serveur::Depot, ErreurServeur> {
            self.0
                .deposer_version(document, instantane, nom_fichier, version_base, commentaire)
        }

        fn signaler(
            &self,
            document: u32,
            geste: crate::serveur::Geste,
        ) -> Result<(), ErreurServeur> {
            self.0.signaler(document, geste)
        }
    }

    #[test]
    fn l_installation_copie_inscrit_et_scelle_le_jeton() {
        let banc = Banc::nouveau("complete");
        let message =
            installer(&banc.moyens(), &banc.client(), &banc.options()).expect("installation");

        assert!(message.contains("utilisateur@exemple.test"));
        assert!(
            banc.emplacements.programme().is_file(),
            "le programme est copié à demeure"
        );
        let ecritures = banc.registre.ecritures();
        assert_eq!(
            ecritures[2].2,
            format!("\"{}\" \"%1\"", banc.emplacements.programme().display())
        );

        // Le jeton est scellé : il ne doit jamais apparaître en clair dans le fichier.
        let jeton = std::fs::read(banc.emplacements.jeton()).expect("fichier de jeton");
        assert!(
            !jeton
                .windows(13)
                .any(|fenetre| fenetre == b"jeton-du-poste")
        );
        assert_eq!(
            CoffreJeton::nouveau(banc.emplacements.jeton())
                .lire(&crate::jeton::ScelleurDeBanc { decalage: 0x11 })
                .expect("lecture du jeton"),
            Some("jeton-du-poste".to_string())
        );

        let configuration =
            Configuration::charger(&banc.emplacements.configuration()).expect("configuration");
        let configuration = configuration.expect("configuration écrite");
        assert_eq!(configuration.serveur, "https://ged.exemple.test");
        assert_eq!(configuration.poste, "POSTE-03");
        assert!(banc.journal.contient("installé"));

        banc.nettoyer();
    }

    #[test]
    fn l_installation_transmet_le_code_et_le_poste() {
        let banc = Banc::nouveau("appairage");
        installer(&banc.moyens(), &banc.client(), &banc.options()).expect("installation");
        let demandes = banc
            .client
            .demandes
            .lock()
            .map(|demandes| demandes.clone())
            .unwrap_or_default();
        assert_eq!(
            demandes,
            vec![(
                "CODE-UNIQUE".to_string(),
                "K7M-4QX".to_string(),
                "POSTE-03".to_string()
            )]
        );

        banc.nettoyer();
    }

    #[test]
    fn une_installation_sans_code_est_refusee_avant_tout_effet() {
        let banc = Banc::nouveau("sans-code");
        let mut options = banc.options();
        options.code = "  ".to_string();

        assert!(matches!(
            installer(&banc.moyens(), &banc.client(), &options),
            Err(ErreurCli::Usage(_))
        ));
        assert!(banc.registre.ecritures().is_empty());
        assert!(!banc.emplacements.configuration().exists());

        banc.nettoyer();
    }

    #[test]
    fn la_desinstallation_retire_le_programme_et_garde_le_travail() {
        let banc = Banc::nouveau("desinstallation");
        installer(&banc.moyens(), &banc.client(), &banc.options()).expect("installation");

        // Un document de travail et un ancien dossier restent sur le poste.
        let travail = banc.emplacements.dossier_travail(42);
        std::fs::create_dir_all(&travail).expect("dossier de travail");
        let document = travail.join("Rapport.docx");
        std::fs::write(&document, b"travail en cours").expect("document");

        let message = desinstaller(&banc.moyens()).expect("désinstallation");

        assert!(message.contains("CONSERVÉS"));
        assert_eq!(banc.registre.suppressions().len(), 1);
        assert!(!banc.emplacements.jeton().exists());
        assert!(!banc.emplacements.configuration().exists());
        assert!(!banc.emplacements.programme().exists(), "programme retiré");
        assert!(
            document.is_file(),
            "le document de travail n’est jamais supprimé"
        );
        assert!(banc.emplacements.journal().exists() || banc.journal.contient("désinstallation"));

        banc.nettoyer();
    }

    #[test]
    fn la_desinstallation_refuse_de_perdre_une_file_non_vide() {
        let banc = Banc::nouveau("file-non-vide");
        installer(&banc.moyens(), &banc.client(), &banc.options()).expect("installation");
        let entree = banc.emplacements.file().join("0000000000001-000000");
        std::fs::create_dir_all(&entree).expect("dossier d’entrée");
        std::fs::write(entree.join("entree.json"), b"{}").expect("entrée");

        let erreur = desinstaller(&banc.moyens()).expect_err("refus attendu");
        assert!(matches!(erreur, ErreurCli::Installation(_)));
        assert!(banc.emplacements.programme().is_file(), "rien n’est retiré");
        assert!(banc.registre.suppressions().is_empty());
        assert!(banc.emplacements.jeton().exists());

        banc.nettoyer();
    }

    #[test]
    fn la_commande_ne_porte_jamais_de_jeton() {
        let options = Options {
            serveur: "https://ged.exemple.test/".to_string(),
            code: "CODE".to_string(),
            verification: "K7M4QX".to_string(),
            poste: None,
        };
        let commande = commande(&options);
        assert!(commande.contains("--serveur \"https://ged.exemple.test\""));
        assert!(commande.contains("--code \"CODE\""));
        assert!(commande.contains("--verification \"K7M4QX\""));
        assert!(!commande.contains("--poste"));
        assert!(!commande.to_lowercase().contains("jeton"));
    }
}
