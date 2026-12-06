using System.IO.Pipes;

namespace Kdocs.AgentPoste.Application;

/// <summary>
/// Canal local entre l'instance qui gère le poste (l'icône) et un réveil par <c>kdocs://</c> : Windows
/// lance un nouveau processus pour chaque lien ; ce processus transmet le lien à l'instance unique, qui
/// seule surveille le dossier et entretient la file. Un seul agent, donc aucune double exécution.
/// </summary>
public static class CanalIpc
{
    public const string Nom = "Kdocs.AgentPoste";

    /// <summary>Transmet un message à l'instance unique. Rend false si aucune instance n'écoute.</summary>
    public static async Task<bool> EnvoyerAsync(string message, int delaiMs = 2000, string nom = Nom)
    {
        try
        {
            using var client = new NamedPipeClientStream(".", nom, PipeDirection.Out);
            await client.ConnectAsync(delaiMs).ConfigureAwait(false);
            using var ecrivain = new StreamWriter(client) { AutoFlush = true };
            await ecrivain.WriteLineAsync(message).ConfigureAwait(false);

            return true;
        }
        catch (TimeoutException)
        {
            return false;
        }
        catch (IOException)
        {
            return false;
        }
    }
}

/// <summary>Serveur du canal : écoute en boucle et confie chaque message reçu au traitement.</summary>
public sealed class ServeurIpc : IDisposable
{
    /// <summary>Attente entre deux tentatives quand le canal est indisponible (jamais une boucle serrée).</summary>
    private static readonly TimeSpan PauseApresErreur = TimeSpan.FromMilliseconds(500);

    /// <summary>Espacement minimal de deux avertissements identiques (le journal reste lisible).</summary>
    private static readonly TimeSpan EspacementAvertissement = TimeSpan.FromSeconds(30);

    private readonly Func<string, Task> _traiter;
    private readonly IJournal _journal;
    private readonly string _nom;
    private readonly CancellationTokenSource _annulation = new();
    private DateTimeOffset _dernierAvertissement = DateTimeOffset.MinValue;

    public ServeurIpc(Func<string, Task> traiter, IJournal journal, string nom = CanalIpc.Nom)
    {
        _traiter = traiter;
        _journal = journal;
        _nom = nom;
    }

    public void Demarrer() => _ = Task.Run(BouclerAsync);

    public void Dispose() => _annulation.Cancel();

    private async Task BouclerAsync()
    {
        while (!_annulation.IsCancellationRequested)
        {
            try
            {
                using var serveur = new NamedPipeServerStream(
                    _nom, PipeDirection.In, 1, PipeTransmissionMode.Byte, PipeOptions.Asynchronous);
                await serveur.WaitForConnectionAsync(_annulation.Token).ConfigureAwait(false);
                using var lecteur = new StreamReader(serveur);
                var message = await lecteur.ReadLineAsync(_annulation.Token).ConfigureAwait(false);
                if (!string.IsNullOrWhiteSpace(message))
                {
                    await _traiter(message).ConfigureAwait(false);
                }
            }
            catch (OperationCanceledException)
            {
                break;
            }
            catch (IOException exception)
            {
                // Canal indisponible (« toutes les instances sont occupées ») : on attend avant de
                // réessayer. Sans cette pause, le serveur tournait en boucle serrée et écrivait des
                // centaines de milliers de lignes (constat du parcours M1 : journal de 64 Mo).
                SignalerUneFois(exception);
                try
                {
                    await Task.Delay(PauseApresErreur, _annulation.Token).ConfigureAwait(false);
                }
                catch (OperationCanceledException)
                {
                    break;
                }
            }
        }
    }

    private void SignalerUneFois(IOException exception)
    {
        var maintenant = DateTimeOffset.UtcNow;
        if (maintenant - _dernierAvertissement < EspacementAvertissement)
        {
            return;
        }

        _dernierAvertissement = maintenant;
        _journal.Avertissement("canal local", $"message non reçu : {exception.Message}");
    }
}
