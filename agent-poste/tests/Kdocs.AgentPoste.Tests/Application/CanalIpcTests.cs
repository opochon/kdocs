using System.IO.Pipes;
using Kdocs.AgentPoste;
using Kdocs.AgentPoste.Application;

namespace Kdocs.AgentPoste.Tests.Application;

/// <summary>
/// Oracle du canal local (lot v5-edition-poste, passe 2) : quand le canal est indisponible
/// (« toutes les instances sont occupées »), le serveur doit attendre avant de réessayer et ne
/// pas noyer le journal. Constat du parcours M1 : 469 765 avertissements en quelques minutes
/// (journal de 64 Mo), pour un seul lien kdocs://.
/// </summary>
public sealed class CanalIpcTests
{
    [Fact]
    public async Task Un_canal_indisponible_n_ecrit_pas_une_boucle_d_avertissements()
    {
        var nom = $"{CanalIpc.Nom}.test.{Guid.NewGuid():N}";
        using var occupant = new NamedPipeServerStream(
            nom, PipeDirection.In, 1, PipeTransmissionMode.Byte, PipeOptions.Asynchronous);
        var journal = new JournalMemoire();
        using var serveur = new ServeurIpc(_ => Task.CompletedTask, journal, nom);

        serveur.Demarrer();
        await Task.Delay(700);

        var avertissements = journal.Lignes.Count(ligne => ligne.Categorie == "canal local");
        Assert.InRange(avertissements, 0, 3);
    }

    [Fact]
    public async Task Le_serveur_recoit_un_message_quand_le_canal_se_libere()
    {
        var nom = $"{CanalIpc.Nom}.test.{Guid.NewGuid():N}";
        var recu = new TaskCompletionSource<string>(TaskCreationOptions.RunContinuationsAsynchronously);
        var journal = new JournalMemoire();
        using var serveur = new ServeurIpc(
            message =>
            {
                recu.TrySetResult(message);
                return Task.CompletedTask;
            },
            journal,
            nom);
        serveur.Demarrer();

        // Le serveur est prêt quand le client arrive : on laisse le tuyau s'ouvrir, puis on envoie.
        await Task.Delay(200);
        Assert.True(await CanalIpc.EnvoyerAsync("kdocs://ouvrir/42", 2000, nom));
        var message = await recu.Task.WaitAsync(TimeSpan.FromSeconds(5));

        Assert.Equal("kdocs://ouvrir/42", message);
        Assert.DoesNotContain(journal.Lignes, ligne => ligne.Niveau == "AVERTISSEMENT");
    }
}
