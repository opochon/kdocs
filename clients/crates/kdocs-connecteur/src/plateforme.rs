//! Ce qui parle au système : DPAPI, registre, ouverture par l'application associée, verrou Office.
//!
//! Tout l'`unsafe` du connecteur est ici, et nulle part ailleurs. Chaque appel vérifie son code de
//! retour et rend une erreur nommée ; aucun `unwrap()` sur une entrée utilisateur.
//!
//! Documentation :
//! - DPAPI : Microsoft Learn « CryptProtectData » (portée utilisateur, jamais `LOCAL_MACHINE`).
//! - protocole : Microsoft Learn « Registering an Application to a URI Scheme ».
//! - ouverture : `ShellExecuteW`, verbe `open` (l'application associée à l'extension).

use crate::erreur::ErreurCli;
use crate::jeton::Scelleur;
use crate::registre::Registre;
use std::path::Path;

#[cfg(windows)]
mod plateforme_windows {
    use super::{ErreurCli, Path, Registre, Scelleur};
    use std::ffi::OsStr;
    use std::os::windows::ffi::OsStrExt;
    use windows_sys::Win32::Foundation::{
        CloseHandle, ERROR_FILE_NOT_FOUND, ERROR_SHARING_VIOLATION, ERROR_SUCCESS, GetLastError,
        LocalFree,
    };
    use windows_sys::Win32::Security::Cryptography::{
        CRYPT_INTEGER_BLOB, CRYPTPROTECT_UI_FORBIDDEN, CryptProtectData, CryptUnprotectData,
    };
    use windows_sys::Win32::Storage::FileSystem::{
        CreateFileW, FILE_ATTRIBUTE_NORMAL, MOVEFILE_DELAY_UNTIL_REBOOT, MoveFileExW, OPEN_EXISTING,
    };
    use windows_sys::Win32::System::Registry::{
        HKEY, HKEY_CURRENT_USER, KEY_ALL_ACCESS, REG_SZ, RegCloseKey, RegCreateKeyExW,
        RegDeleteTreeW, RegSetValueExW,
    };
    use windows_sys::Win32::UI::Shell::ShellExecuteW;
    use windows_sys::Win32::UI::WindowsAndMessaging::SW_SHOWNORMAL;

    /// Chaîne large terminée par zéro, vivante le temps de l'appel.
    fn large(valeur: &OsStr) -> Vec<u16> {
        let mut large: Vec<u16> = valeur.encode_wide().collect();
        large.push(0);
        large
    }

    fn large_texte(valeur: &str) -> Vec<u16> {
        large(OsStr::new(valeur))
    }

    /// Scelleur réel : DPAPI, portée de l'utilisateur courant.
    pub struct ScelleurDpapi;

    impl Scelleur for ScelleurDpapi {
        fn sceller(&self, clair: &[u8]) -> Result<Vec<u8>, ErreurCli> {
            let entree = CRYPT_INTEGER_BLOB {
                cbData: u32::try_from(clair.len())
                    .map_err(|_| ErreurCli::Jeton("jeton trop long pour DPAPI".to_string()))?,
                pbData: clair.as_ptr().cast_mut(),
            };
            let mut sortie = CRYPT_INTEGER_BLOB::default();
            // SAFETY : `entree` pointe sur `clair`, vivant pendant l'appel ; `sortie` est allouée
            // par crypt32 et libérée par `LocalFree` juste après la copie. Aucun prompt d'interface
            // (`CRYPTPROTECT_UI_FORBIDDEN`) : le connecteur tourne sans fenêtre.
            let resultat = unsafe {
                CryptProtectData(
                    &entree,
                    std::ptr::null(),
                    std::ptr::null(),
                    std::ptr::null(),
                    std::ptr::null(),
                    CRYPTPROTECT_UI_FORBIDDEN,
                    &mut sortie,
                )
            };
            if resultat == 0 {
                let code = unsafe { GetLastError() };
                return Err(ErreurCli::Jeton(format!(
                    "DPAPI a refusé de sceller le jeton (code Windows {code})"
                )));
            }
            // SAFETY : en cas de succès, crypt32 garantit `pbData` non nul et `cbData` octets valides.
            let scelle = unsafe {
                std::slice::from_raw_parts(sortie.pbData.cast_const(), sortie.cbData as usize)
            }
            .to_vec();
            unsafe {
                LocalFree(sortie.pbData.cast());
            }

            Ok(scelle)
        }

        fn ouvrir(&self, scelle: &[u8]) -> Result<Vec<u8>, ErreurCli> {
            let entree = CRYPT_INTEGER_BLOB {
                cbData: u32::try_from(scelle.len())
                    .map_err(|_| ErreurCli::Jeton("blob DPAPI trop long".to_string()))?,
                pbData: scelle.as_ptr().cast_mut(),
            };
            let mut sortie = CRYPT_INTEGER_BLOB::default();
            // SAFETY : même contrat que ci-dessus ; un blob d'un autre utilisateur est refusé par
            // crypt32, ce que le code de retour traduit en erreur nommée.
            let resultat = unsafe {
                CryptUnprotectData(
                    &entree,
                    std::ptr::null_mut(),
                    std::ptr::null(),
                    std::ptr::null(),
                    std::ptr::null(),
                    CRYPTPROTECT_UI_FORBIDDEN,
                    &mut sortie,
                )
            };
            if resultat == 0 {
                let code = unsafe { GetLastError() };
                return Err(ErreurCli::Jeton(format!(
                    "DPAPI n’a pas pu ouvrir le jeton (code Windows {code}) : ce poste n’est pas \
                     celui de l’appairage, ou le profil a changé — relancez l’installation"
                )));
            }
            // SAFETY : voir `sceller`.
            let clair = unsafe {
                std::slice::from_raw_parts(sortie.pbData.cast_const(), sortie.cbData as usize)
            }
            .to_vec();
            unsafe {
                LocalFree(sortie.pbData.cast());
            }

            Ok(clair)
        }
    }

    /// Registre réel, sous `HKEY_CURRENT_USER` : aucun droit administrateur.
    pub struct RegistreWindows;

    fn ouvrir_cle(cle: &str) -> Result<HKEY, ErreurCli> {
        let chemin = large_texte(cle);
        let mut handle: HKEY = std::ptr::null_mut();
        // SAFETY : chemin est terminé par zéro et vit pendant l'appel ; les autres arguments sont
        // des valeurs nulles documentées (classe, options, attributs de sécurité).
        let code = unsafe {
            RegCreateKeyExW(
                HKEY_CURRENT_USER,
                chemin.as_ptr(),
                0,
                std::ptr::null(),
                0,
                KEY_ALL_ACCESS,
                std::ptr::null(),
                &mut handle,
                std::ptr::null_mut(),
            )
        };
        if code != ERROR_SUCCESS {
            return Err(ErreurCli::Registre(format!(
                "la clé HKCU\\{cle} est inaccessible (code Windows {code})"
            )));
        }

        Ok(handle)
    }

    impl Registre for RegistreWindows {
        fn ecrire(&self, cle: &str, nom: &str, valeur: &str) -> Result<(), ErreurCli> {
            let handle = ouvrir_cle(cle)?;
            let nom_large = large_texte(nom);
            // REG_SZ : la valeur est du texte UTF-16, terminé par zéro.
            let mut donnees = large_texte(valeur);
            // SAFETY : `donnees` vit pendant l'appel, `cbdata` est sa taille en octets.
            let code = unsafe {
                RegSetValueExW(
                    handle,
                    if nom.is_empty() {
                        std::ptr::null()
                    } else {
                        nom_large.as_ptr()
                    },
                    0,
                    REG_SZ,
                    donnees.as_mut_ptr().cast(),
                    u32::try_from(donnees.len() * std::mem::size_of::<u16>()).unwrap_or(u32::MAX),
                )
            };
            unsafe {
                RegCloseKey(handle);
            }
            if code != ERROR_SUCCESS {
                return Err(ErreurCli::Registre(format!(
                    "la valeur {nom:?} de HKCU\\{cle} n’a pas pu être écrite (code Windows {code})"
                )));
            }

            Ok(())
        }

        fn supprimer(&self, cle: &str) -> Result<(), ErreurCli> {
            let chemin = large_texte(cle);
            // SAFETY : clé de l'utilisateur courant, chemin terminé par zéro.
            let code = unsafe { RegDeleteTreeW(HKEY_CURRENT_USER, chemin.as_ptr()) };
            if code == ERROR_SUCCESS || code == ERROR_FILE_NOT_FOUND {
                return Ok(());
            }

            Err(ErreurCli::Registre(format!(
                "HKCU\\{cle} n’a pas pu être retirée (code Windows {code})"
            )))
        }
    }

    /// Ouvre un fichier avec l'application associée (ShellExecute, verbe `open`).
    pub fn ouvrir(chemin: &Path) -> Result<(), ErreurCli> {
        let verbe = large_texte("open");
        let fichier = large(chemin.as_os_str());
        // SAFETY : trois chaînes terminées par zéro, vivantes pendant l'appel ; pas de fenêtre
        // propriétaire (le connecteur n'en a pas).
        let resultat = unsafe {
            ShellExecuteW(
                std::ptr::null_mut(),
                verbe.as_ptr(),
                fichier.as_ptr(),
                std::ptr::null(),
                std::ptr::null(),
                SW_SHOWNORMAL,
            )
        };
        let code = resultat as usize;
        if code <= 32 {
            return Err(ErreurCli::Fichier(format!(
                "aucune application n’a pu ouvrir {} (ShellExecute, code {code}) : \
                 installez Word, Excel ou PowerPoint, ou associez l’extension",
                chemin.display()
            )));
        }

        Ok(())
    }

    /// Vrai quand une application tient encore le fichier (Word garde un verrou d'écriture).
    ///
    /// Deux signaux, dans cet ordre : le fichier témoin `~$<nom>` d'Office, puis une ouverture
    /// exclusive refusée. Aucun des deux ne modifie le document.
    pub fn fichier_tenu(chemin: &Path) -> bool {
        if let Some(dossier) = chemin.parent()
            && let Some(nom) = chemin.file_name().and_then(|nom| nom.to_str())
        {
            let temoin = dossier.join(format!("~${nom}"));
            if temoin.is_file() {
                return true;
            }
        }

        let fichier = large(chemin.as_os_str());
        // SAFETY : chemin terminé par zéro ; `dwShareMode = 0` demande l'exclusivité et échoue si
        // une autre application tient le fichier. Le handle est refermé aussitôt.
        let handle = unsafe {
            CreateFileW(
                fichier.as_ptr(),
                windows_sys::Win32::Foundation::GENERIC_READ,
                0,
                std::ptr::null(),
                OPEN_EXISTING,
                FILE_ATTRIBUTE_NORMAL,
                std::ptr::null_mut(),
            )
        };
        if handle == windows_sys::Win32::Foundation::INVALID_HANDLE_VALUE {
            let code = unsafe { GetLastError() };
            return code == ERROR_SHARING_VIOLATION;
        }
        unsafe {
            CloseHandle(handle);
        }

        false
    }

    /// Marque un fichier pour suppression au prochain redémarrage (un exécutable en cours ne peut
    /// pas se supprimer lui-même). Rend faux si Windows refuse.
    pub fn supprimer_au_redemarrage(chemin: &Path) -> bool {
        let fichier = large(chemin.as_os_str());
        // SAFETY : chemin terminé par zéro ; pas de nouveau nom, indicateur documenté.
        let code = unsafe {
            MoveFileExW(
                fichier.as_ptr(),
                std::ptr::null(),
                MOVEFILE_DELAY_UNTIL_REBOOT,
            )
        };

        code != 0
    }

    /// Nom du poste tel que Windows le connaît (`COMPUTERNAME`), jamais vide.
    pub fn nom_du_poste() -> String {
        std::env::var("COMPUTERNAME")
            .ok()
            .map(|nom| nom.trim().to_string())
            .filter(|nom| !nom.is_empty())
            .unwrap_or_else(|| "poste".to_string())
    }
}

#[cfg(not(windows))]
mod plateforme_autre {
    use super::{ErreurCli, Path, Registre, Scelleur};

    /// Hors Windows, le connecteur n'est pas livré : chaque geste est nommé, jamais simulé.
    pub struct ScelleurDpapi;

    impl Scelleur for ScelleurDpapi {
        fn sceller(&self, _clair: &[u8]) -> Result<Vec<u8>, ErreurCli> {
            Err(ErreurCli::Jeton(
                "DPAPI n’existe que sous Windows".to_string(),
            ))
        }

        fn ouvrir(&self, _scelle: &[u8]) -> Result<Vec<u8>, ErreurCli> {
            Err(ErreurCli::Jeton(
                "DPAPI n’existe que sous Windows".to_string(),
            ))
        }
    }

    pub struct RegistreWindows;

    impl Registre for RegistreWindows {
        fn ecrire(&self, _cle: &str, _nom: &str, _valeur: &str) -> Result<(), ErreurCli> {
            Err(ErreurCli::Registre(
                "le registre n’existe que sous Windows".to_string(),
            ))
        }

        fn supprimer(&self, _cle: &str) -> Result<(), ErreurCli> {
            Err(ErreurCli::Registre(
                "le registre n’existe que sous Windows".to_string(),
            ))
        }
    }

    pub fn ouvrir(chemin: &Path) -> Result<(), ErreurCli> {
        Err(ErreurCli::Fichier(format!(
            "aucune application associée hors Windows pour {}",
            chemin.display()
        )))
    }

    pub fn fichier_tenu(chemin: &Path) -> bool {
        !chemin.exists()
    }

    pub fn supprimer_au_redemarrage(_chemin: &Path) -> bool {
        false
    }

    pub fn nom_du_poste() -> String {
        std::env::var("HOSTNAME")
            .ok()
            .unwrap_or_else(|| "poste".to_string())
    }
}

#[cfg(not(windows))]
pub use plateforme_autre::*;
#[cfg(windows)]
pub use plateforme_windows::*;

/// Scelleur du poste : DPAPI, portée utilisateur.
pub fn scelleur() -> Box<dyn Scelleur> {
    Box::new(ScelleurDpapi)
}

/// Registre du poste : `HKEY_CURRENT_USER`, aucun droit administrateur.
pub fn registre() -> Box<dyn Registre> {
    Box::new(RegistreWindows)
}
