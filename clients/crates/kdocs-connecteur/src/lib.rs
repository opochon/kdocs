//! Connecteur K-Docs : lien `kdocs://`, ouverture Office, versions, file d'envoi, purge.
//!
//! Ce binaire ne réimplémente aucune règle du socle : l'empreinte, le zéro delta, la purge et
//! l'analyse du lien viennent de `kdocs-core`. Il compose ces règles avec le contrat HTTP du
//! serveur (`src/Edition/Api.php`, `src/Jonctions/AppairageApi.php`).
//!
//! Commandes :
//! ```text
//! kdocs-connecteur installer --serveur URL --code CODE --verification V [--poste NOM]
//! kdocs-connecteur desinstaller
//! kdocs-connecteur kdocs://ouvrir/<id>
//! kdocs-connecteur version
//! ```

pub mod emplacements;
pub mod erreur;
pub mod file_envoi;
pub mod horloge;
pub mod installation;
pub mod jeton;
pub mod journal;
pub mod noms;
pub mod ouverture;
pub mod plateforme;
pub mod registre;
pub mod serveur;

use emplacements::Emplacements;
use erreur::ErreurCli;
use horloge::HorlogePartagee;
use journal::JournalPartage;
use kdocs_core::lien;
use serveur::ClientHttp;
use std::path::PathBuf;
use std::sync::Arc;

/// Ce que la ligne de commande demande.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Commande {
    Installer(installation::Options),
    Desinstaller,
    Ouvrir(u32),
    Version,
}

/// Analyse stricte de la ligne de commande. Aucune option inconnue n'est tolérée.
pub fn analyser(arguments: &[String]) -> Result<Commande, ErreurCli> {
    match arguments {
        [lien_texte] if lien_texte.starts_with(lien::SCHEMA) => {
            Ok(Commande::Ouvrir(lien::analyser(lien_texte)?.document))
        }
        [commande] if commande == "desinstaller" => Ok(Commande::Desinstaller),
        [commande] if commande == "version" => Ok(Commande::Version),
        [commande, reste @ ..] if commande == "installer" => {
            Ok(Commande::Installer(options(reste)?))
        }
        [] => Err(ErreurCli::Usage(
            "aucune commande : « installer », « desinstaller », « version » ou un lien kdocs://ouvrir/<id>"
                .to_string(),
        )),
        [commande, ..] => Err(ErreurCli::Usage(format!(
            "commande inconnue « {commande} » : « installer », « desinstaller », « version » \
             ou un lien kdocs://ouvrir/<id>"
        ))),
    }
}

fn options(reste: &[String]) -> Result<installation::Options, ErreurCli> {
    let mut serveur: Option<String> = None;
    let mut code: Option<String> = None;
    let mut verification: Option<String> = None;
    let mut poste: Option<String> = None;

    let mut index = 0;
    while index < reste.len() {
        let argument = &reste[index];
        let (nom, valeur_inline) = match argument.split_once('=') {
            Some((nom, valeur)) if nom.starts_with("--") => {
                (nom.to_string(), Some(valeur.to_string()))
            }
            _ => (argument.clone(), None),
        };
        let cible = match nom.as_str() {
            "--serveur" => &mut serveur,
            "--code" => &mut code,
            "--verification" => &mut verification,
            "--poste" => &mut poste,
            _ => {
                return Err(ErreurCli::Usage(format!(
                    "option inconnue « {argument} » pour installer"
                )));
            }
        };
        let valeur = match valeur_inline {
            Some(valeur) => valeur,
            None => {
                let suivante = reste
                    .get(index + 1)
                    .filter(|suivante| !suivante.starts_with("--"));
                index += 1;
                suivante
                    .cloned()
                    .ok_or_else(|| ErreurCli::Usage(format!("l’option {nom} attend une valeur")))?
            }
        };
        if cible.is_some() {
            return Err(ErreurCli::Usage(format!(
                "l’option {nom} est donnée deux fois"
            )));
        }
        *cible = Some(valeur);
        index += 1;
    }

    let manquants: Vec<&str> = [
        serveur.is_none().then_some("--serveur"),
        code.is_none().then_some("--code"),
        verification.is_none().then_some("--verification"),
    ]
    .into_iter()
    .flatten()
    .collect();
    if !manquants.is_empty() {
        return Err(ErreurCli::Usage(format!(
            "installer : option(s) requise(s) {} (exemple : kdocs-connecteur.exe installer \
             --serveur https://ged.exemple.ch --code CODE --verification K7M4QX)",
            manquants.join(", ")
        )));
    }

    Ok(installation::Options {
        serveur: serveur.unwrap_or_default(),
        code: code.unwrap_or_default(),
        verification: verification.unwrap_or_default(),
        poste,
    })
}

/// Exécute la commande demandée et rend le texte à afficher.
pub fn executer(arguments: &[String]) -> Result<String, ErreurCli> {
    match analyser(arguments)? {
        Commande::Version => Ok(format!("kdocs-connecteur {}", env!("CARGO_PKG_VERSION"))),
        Commande::Installer(options) => installer(options),
        Commande::Desinstaller => desinstaller(),
        Commande::Ouvrir(document) => ouvrir(document),
    }
}

fn moyens_journal() -> Result<(Emplacements, JournalPartage), ErreurCli> {
    let emplacements = Emplacements::par_defaut()?;
    let journal = journal::journal_du_poste(&emplacements.journal())?;

    Ok((emplacements, journal))
}

fn installer(options: installation::Options) -> Result<String, ErreurCli> {
    let (emplacements, journal) = moyens_journal()?;
    let horloge: HorlogePartagee = Arc::new(horloge::HorlogeSysteme);
    let client = ClientHttp::nouveau(&options.serveur, "")?;
    let courant = std::env::current_exe().map_err(|erreur| {
        ErreurCli::Installation(format!("chemin du programme introuvable : {erreur}"))
    })?;

    let moyens = installation::Moyens {
        emplacements,
        registre: plateforme::registre(),
        scelleur: plateforme::scelleur(),
        journal,
        horloge,
        chemin_programme_courant: courant,
    };

    installation::installer(&moyens, &client, &options)
}

fn desinstaller() -> Result<String, ErreurCli> {
    let (emplacements, journal) = moyens_journal()?;
    let horloge: HorlogePartagee = Arc::new(horloge::HorlogeSysteme);
    let courant = std::env::current_exe().unwrap_or_else(|_| PathBuf::from("kdocs-connecteur.exe"));

    let moyens = installation::Moyens {
        emplacements,
        registre: plateforme::registre(),
        scelleur: plateforme::scelleur(),
        journal,
        horloge,
        chemin_programme_courant: courant,
    };

    installation::desinstaller(&moyens)
}

fn ouvrir(document: u32) -> Result<String, ErreurCli> {
    let (emplacements, journal) = moyens_journal()?;
    let horloge: HorlogePartagee = Arc::new(horloge::HorlogeSysteme);

    let configuration = installation::Configuration::charger(&emplacements.configuration())?
        .ok_or_else(|| {
            ErreurCli::Configuration(
                "ce poste n’est pas appairé : lancez d’abord « kdocs-connecteur.exe installer \
                 --serveur … --code … --verification … »"
                    .to_string(),
            )
        })?;
    let coffre = jeton::CoffreJeton::nouveau(emplacements.jeton());
    let scelleur = plateforme::scelleur();
    let jeton = coffre.lire(scelleur.as_ref())?.ok_or_else(|| {
        ErreurCli::Jeton(
            "aucun jeton sur ce poste : relancez l’installation pour l’appairer".to_string(),
        )
    })?;

    let client: Arc<dyn serveur::ClientEdition> =
        Arc::new(ClientHttp::nouveau(&configuration.serveur, &jeton)?);
    let file = file_envoi::GestionnaireFileEnvoi::nouveau(
        emplacements.file(),
        client.clone(),
        journal.clone(),
        horloge.clone(),
    );

    let mut session =
        ouverture::Session::ouvrir(&emplacements, document, client, file, journal, horloge)?
            .avec_reglages(ouverture::Reglages::du_poste());

    let chemin = session.chemin().to_path_buf();
    session.lancer_application()?;
    let bilan = session.veiller()?.unwrap_or(ouverture::Bilan {
        purge: false,
        envois_en_attente: 0,
        jamais_ouvert: false,
    });

    if bilan.purge {
        Ok(format!(
            "Document {document} fermé et versionné ; document de travail purgé ({}).",
            chemin.display()
        ))
    } else if bilan.jamais_ouvert {
        Ok(format!(
            "Document {document} : l’application ne l’a jamais ouvert ; le document de travail \
             est CONSERVÉ dans {}.",
            session.dossier().display()
        ))
    } else if bilan.envois_en_attente > 0 {
        Ok(format!(
            "Document {document} fermé. {} envoi(s) en attente : le document de travail est \
             CONSERVÉ dans {} et repartira au prochain contact.",
            bilan.envois_en_attente,
            session.dossier().display()
        ))
    } else {
        Ok(format!(
            "Document {document} fermé ; le document de travail est conservé dans {}.",
            session.dossier().display()
        ))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(valeurs: &[&str]) -> Vec<String> {
        valeurs.iter().map(|valeur| (*valeur).to_string()).collect()
    }

    #[test]
    fn un_lien_valide_ouvre_le_document() {
        assert_eq!(
            analyser(&args(&["kdocs://ouvrir/42"])),
            Ok(Commande::Ouvrir(42))
        );
    }

    #[test]
    fn un_lien_forge_est_refuse_nomme() {
        assert_eq!(
            analyser(&args(&["kdocs://ouvrir/42/x"])),
            Err(ErreurCli::Lien(lien::ErreurLien::Identifiant))
        );
        assert!(matches!(
            analyser(&args(&["https://ouvrir/42"])),
            Err(ErreurCli::Usage(_))
        ));
    }

    #[test]
    fn l_installation_exige_les_trois_options() {
        assert!(matches!(
            analyser(&args(&["installer", "--serveur", "https://ged.exemple.ch"])),
            Err(ErreurCli::Usage(cause)) if cause.contains("--code")
        ));
    }

    #[test]
    fn l_installation_lit_les_options_dans_les_deux_formes() {
        let commande = analyser(&args(&[
            "installer",
            "--serveur=https://ged.exemple.ch",
            "--code",
            "CODE",
            "--verification",
            "K7M4QX",
            "--poste",
            "POSTE-01",
        ]));
        assert_eq!(
            commande,
            Ok(Commande::Installer(installation::Options {
                serveur: "https://ged.exemple.ch".to_string(),
                code: "CODE".to_string(),
                verification: "K7M4QX".to_string(),
                poste: Some("POSTE-01".to_string()),
            }))
        );
    }

    #[test]
    fn une_option_inconnue_ou_doublee_est_refusee() {
        assert!(matches!(
            analyser(&args(&[
                "installer",
                "--serveur",
                "https://ged.exemple.ch",
                "--code",
                "C",
                "--verification",
                "V",
                "--inconnu"
            ])),
            Err(ErreurCli::Usage(_))
        ));
        assert!(matches!(
            analyser(&args(&[
                "installer",
                "--serveur",
                "https://a",
                "--serveur",
                "https://b",
                "--code",
                "C",
                "--verification",
                "V"
            ])),
            Err(ErreurCli::Usage(_))
        ));
    }

    #[test]
    fn les_commandes_simples_sont_reconnues() {
        assert_eq!(
            analyser(&args(&["desinstaller"])),
            Ok(Commande::Desinstaller)
        );
        assert_eq!(analyser(&args(&["version"])), Ok(Commande::Version));
        assert!(analyser(&[]).is_err());
        assert!(analyser(&args(&["ouvrir"])).is_err());
    }

    #[test]
    fn les_erreurs_sont_lisibles_et_ne_divulguent_rien() {
        let erreur = analyser(&args(&["kdocs://ouvrir/0"])).expect_err("refus");
        assert!(erreur.to_string().contains("lien refusé"));
    }
}
