using Kdocs.AgentPoste.Secours;
using Kdocs.AgentPoste.Serveur;

namespace Kdocs.AgentPoste.Application;

/// <summary>
/// Entretient le verrou INFORMATIF « ouvert par X sur POSTE depuis HH:MM » : ouverture signalée quand un
/// document de travail est ouvert dans Office, signal régulier tant qu'il l'est, fermeture quand il ne
/// l'est plus. Aucun déverrouillage manuel ; sans signal, le serveur affiche « peut-être abandonné ».
/// </summary>
public sealed class ServiceOuvertures
{
    private readonly IClientEdition _client;
    private readonly RacineAgent _racine;
    private readonly IJournal _journal;
    private readonly HashSet<int> _ouverts = [];
    /// <summary>Documents refusés définitivement (supprimés, droits retirés) : ne plus les suivre.</summary>
    private readonly HashSet<int> _ignores = [];

    public ServiceOuvertures(IClientEdition client, RacineAgent racine, IJournal journal)
    {
        _client = client;
        _racine = racine;
        _journal = journal;
    }

    public async Task EntretenirAsync(IReadOnlyList<DocumentOffice> documentsOffice, CancellationToken annulation = default)
    {
        var maintenant = documentsOffice
            .Select(document => _racine.DocumentDansTravail(document.Chemin))
            .Where(id => id is not null)
            .Select(id => id!.Value)
            .ToHashSet();

        // Un document d'une session précédente peut avoir été supprimé de la GED : son ouverture est
        // refusée (404) et ne doit pas interrompre l'entretien des AUTRES documents. Chaque geste est
        // donc isolé ; une fermeture qui échoue (réseau) est retentée à la passe suivante.
        var restants = new HashSet<int>();
        foreach (var document in maintenant.Except(_ouverts).Except(_ignores))
        {
            try
            {
                await _client.OuvrirAsync(document, annulation).ConfigureAwait(false);
                _ignores.Remove(document);
                _journal.Info("ouverture", $"document {document} signalé ouvert");
            }
            catch (ErreurServeur erreur) when (erreur.EstRefusDefinitif)
            {
                // Réessayer n'y changera rien : on cesse de suivre ce document fantôme, sans le
                // faire passer pour « ouvert » (il n'apparaîtra pas dans Ouverts).
                _ignores.Add(document);
                _journal.Avertissement("ouverture", $"document {document} non suivi : {erreur.MessageUtilisateur}");
            }
            catch (Exception exception) when (exception is not OperationCanceledException)
            {
                _journal.Avertissement("ouverture", $"document {document} non signalé (nouvel essai) : {exception.Message}");
            }
        }

        foreach (var document in maintenant.Intersect(_ouverts))
        {
            try
            {
                await _client.SignalerAsync(document, annulation).ConfigureAwait(false);
            }
            catch (Exception exception) when (exception is not OperationCanceledException)
            {
                _journal.Avertissement("ouverture", $"signal du document {document} impossible : {exception.Message}");
            }
        }

        foreach (var document in _ouverts.Except(maintenant))
        {
            try
            {
                await _client.FermerAsync(document, annulation).ConfigureAwait(false);
                _journal.Info("ouverture", $"document {document} signalé fermé");
            }
            catch (Exception exception) when (exception is not OperationCanceledException)
            {
                restants.Add(document);
                _journal.Avertissement("ouverture", $"fermeture du document {document} impossible (nouvel essai) : {exception.Message}");
            }
        }

        _ouverts.Clear();
        _ouverts.UnionWith(maintenant.Except(_ignores));
        _ouverts.UnionWith(restants);
    }

    public IReadOnlySet<int> Ouverts => _ouverts;
}
