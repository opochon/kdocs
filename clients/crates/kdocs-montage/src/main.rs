use std::process::ExitCode;

fn main() -> ExitCode {
    let arguments: Vec<String> = std::env::args().skip(1).collect();
    match kdocs_montage::executer(&arguments, lettre_systeme()) {
        Ok(sortie) => {
            println!("{sortie}");
            ExitCode::SUCCESS
        }
        Err(erreur) => {
            eprintln!("refus : {erreur:?}");
            ExitCode::from(2)
        }
    }
}

fn lettre_systeme() -> Option<char> {
    std::env::var("SystemDrive")
        .ok()
        .and_then(|valeur| valeur.chars().next())
}
