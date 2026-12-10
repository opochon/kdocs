//! Socle commun des trois clients K-Docs.
//!
//! Les règles qui doivent être vraies partout vivent ici, en fonctions pures et testées :
//! empreinte du contenu, décision de version (zéro delta), rolling, purge, analyse du lien
//! `kdocs://`, coffre et révocation. Un binaire compose ces règles, il ne les réimplémente pas.

#![forbid(unsafe_code)]

pub mod chiffrement;
pub mod contenu;
pub mod delta;
pub mod empreinte;
pub mod lien;
pub mod purge;
pub mod revocation;
pub mod rolling;
pub mod version;
