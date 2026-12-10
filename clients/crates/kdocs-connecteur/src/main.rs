use std::process::ExitCode;

fn main() -> ExitCode {
    let arguments: Vec<String> = std::env::args().skip(1).collect();
    match kdocs_connecteur::executer(&arguments) {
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
