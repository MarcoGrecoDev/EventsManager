<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\User;
use App\Support\AdminNotifier;
use App\Support\OspitiGuestStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class GuestController extends Controller
{
    public function addGuest(Event $event)
    {
        if (!Auth::check() || !Auth::user()->isApproved()) {
            return back()->with('error', 'Devi essere un utente approvato per gestire gli ospiti.');
        }

        $participation = $event->participants()->where('utente.userID', Auth::id())->first();
        if (!$participation) {
            return back()->with('error', 'Devi prima iscriverti all\'evento per portare ospiti.');
        }

        if (!$event->allow_guests) {
            return back()->with('error', 'Questo evento non permette di portare ospiti.');
        }

        if (!$event->isRegistrationOpen()) {
            return back()->with('error', 'Le iscrizioni a questo evento sono chiuse: non puoi aggiungere altri ospiti.');
        }

        $currentGuests = (int) ($participation->pivot->amici ?? 0);
        $maxGuests = (int) ($event->max_guests_per_user ?? 10);
        if ($maxGuests < 1) {
            $maxGuests = 10;
        }

        if ($currentGuests >= $maxGuests) {
            return back()->with('error', 'Hai raggiunto il limite massimo di ' . $maxGuests . ' ospiti per questo evento.');
        }

        if ($event->isFull()) {
            return back()->with('error', 'L\'evento è al completo, non puoi aggiungere altri ospiti.');
        }

        try {
            $entries = OspitiGuestStore::decode($participation->pivot->ospiti_inseriti_il ?? null);
            $entries = OspitiGuestStore::normalizeToCount($entries, $currentGuests, $participation->pivot);
            $entries[] = [
                'at' => now()->format('Y-m-d H:i:s'),
                'nome' => '',
            ];

            $event->participants()->updateExistingPivot(Auth::id(), [
                'amici' => $currentGuests + 1,
                'ospiti_inseriti_il' => OspitiGuestStore::encode($entries),
            ]);

            // La notifica all'organizzatore parte solo quando l'ospite ha
            // davvero un nome (vedi updateGuestName), non già qui: a questo
            // punto è solo una riga vuota, non ancora un amico inserito.

            $newGuestsCount = $currentGuests + 1;

            return back()->with('success', "Aggiunta una riga amico ({$newGuestsCount} di {$maxGuests}): inserisci il nome nel campo sotto. Puoi portare fino a {$maxGuests} ospiti per questo evento.")
                ->with('scrollTo', 'participant-' . Auth::id());
        } catch (\Exception $e) {
            \Log::error('Errore aggiunta ospite: ' . $e->getMessage());

            return back()->with('error', 'Errore durante l\'aggiunta dell\'ospite.');
        }
    }

    public function removeGuest(Request $request, Event $event)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $validated = $request->validate([
            'guest_index' => 'required|integer|min:0',
        ]);

        $participation = $event->participants()->where('utente.userID', Auth::id())->first();
        if (!$participation) {
            return back()->with('error', 'Non sei iscritto a questo evento.');
        }

        $result = $this->performGuestRemoval($event, Auth::id(), $participation, (int) $validated['guest_index']);
        if ($result['error'] !== null) {
            return back()->with('error', $result['error']);
        }

        return back()->with($result['message'] ? ['success' => $result['message']] : [])
            ->with('scrollTo', 'participant-' . Auth::id());
    }

    /**
     * Stessa rimozione di un ospite, ma eseguita dall'admin o dall'organizzatore
     * dell'evento per conto di un altro iscritto (es. l'iscritto non riesce a
     * farlo da solo).
     */
    public function adminRemoveGuest(Request $request, Event $event, User $user)
    {
        $actor = Auth::user();
        $isAllowed = $actor && ($actor->isAdmin() || (int) $event->id_organizzatore === (int) $actor->getKey());
        if (!$isAllowed) {
            abort(403);
        }

        $validated = $request->validate([
            'guest_index' => 'required|integer|min:0',
        ]);

        $participation = $event->participants()->where('utente.userID', $user->getKey())->first();
        if (!$participation) {
            return back()->with('error', $user->nickname . ' non è iscritto a questo evento.');
        }

        $result = $this->performGuestRemoval($event, $user->getKey(), $participation, (int) $validated['guest_index']);
        if ($result['error'] !== null) {
            return back()->with('error', $result['error']);
        }

        return back()->with($result['message'] ? ['success' => $result['message']] : []);
    }

    /**
     * Logica comune di rimozione ospite, condivisa tra chi rimuove il proprio
     * amico e l'admin/organizzatore che lo rimuove per conto di un iscritto.
     */
    private function performGuestRemoval(Event $event, int $participantUserId, $participation, int $idx): array
    {
        $currentGuests = (int) ($participation->pivot->amici ?? 0);

        if ($currentGuests <= 0) {
            return ['error' => 'Non ci sono ospiti da rimuovere.', 'message' => null];
        }

        if ($idx >= $currentGuests) {
            return ['error' => 'Selezione amico non valida.', 'message' => null];
        }

        try {
            $entries = OspitiGuestStore::decode($participation->pivot->ospiti_inseriti_il ?? null);
            $entries = OspitiGuestStore::normalizeToCount($entries, $currentGuests, $participation->pivot);
            $removedHadName = trim((string) ($entries[$idx]['nome'] ?? '')) !== '';
            array_splice($entries, $idx, 1);

            $event->participants()->updateExistingPivot($participantUserId, [
                'amici' => $currentGuests - 1,
                'ospiti_inseriti_il' => OspitiGuestStore::encode($entries),
            ]);

            // Notifica l'organizzatore solo se l'ospite aveva davvero un nome:
            // annullare una riga ancora vuota (es. "Annulla" prima di scrivere
            // il nome) non ha mai davvero aggiunto nessun amico all'elenco.
            if ($removedHadName) {
                AdminNotifier::notifyGuestRemovedFromEvent($event, Auth::user());
            }

            // Rimuovere un ospite libera un posto esattamente come una cancellazione
            // completa: avvisa chi e' primo in lista d'attesa (e per conoscenza l'admin),
            // indipendentemente dal nome: quel posto era comunque riservato.
            \App\Support\WaitlistNotifier::notifyNextIfAny($event);

            // Se l'ospite non aveva ancora un nome (es. aggiunto per sbaglio e poi
            // annullato con "Annulla" prima di scrivere il nome), "Amico rimosso
            // dall'elenco" sarebbe ingannevole: non e' mai stato davvero inserito.
            return ['error' => null, 'message' => $removedHadName ? 'Amico rimosso dall\'elenco.' : null];
        } catch (\Exception $e) {
            \Log::error('Errore rimozione ospite: ' . $e->getMessage());

            return ['error' => 'Errore durante la rimozione dell\'ospite.', 'message' => null];
        }
    }

    public function updateGuestName(Request $request, Event $event)
    {
        if (!Auth::check() || !Auth::user()->isApproved()) {
            return back()->with('error', 'Non autorizzato.');
        }

        $validated = $request->validate([
            'guest_index' => 'required|integer|min:0',
            'nome' => 'required|string|min:2|max:120',
        ]);

        $participation = $event->participants()->where('utente.userID', Auth::id())->first();
        if (!$participation) {
            return back()->with('error', 'Non sei iscritto a questo evento.');
        }

        $amici = (int) ($participation->pivot->amici ?? 0);
        if ($validated['guest_index'] >= $amici) {
            return back()->with('error', 'Indice ospite non valido.');
        }

        try {
            $entries = OspitiGuestStore::decode($participation->pivot->ospiti_inseriti_il ?? null);
            $entries = OspitiGuestStore::normalizeToCount($entries, $amici, $participation->pivot);
            $isFirstTimeNamed = trim((string) ($entries[$validated['guest_index']]['nome'] ?? '')) === '';
            $entries[$validated['guest_index']]['nome'] = trim((string) ($validated['nome'] ?? ''));

            $event->participants()->updateExistingPivot(Auth::id(), [
                'ospiti_inseriti_il' => OspitiGuestStore::encode($entries),
            ]);

            // Notifica l'organizzatore solo la prima volta che l'ospite riceve
            // un nome (non ad ogni correzione successiva del nome gia' inserito).
            if ($isFirstTimeNamed) {
                AdminNotifier::notifyGuestAddedToEvent($event, Auth::user());
            }

            $maxGuests = (int) ($event->max_guests_per_user ?? 10);
            if ($maxGuests < 1) {
                $maxGuests = 10;
            }

            return back()->with('success', "Nome amico aggiornato ({$amici} di {$maxGuests}). Puoi portare fino a {$maxGuests} ospiti per questo evento.")
                ->with('scrollTo', 'participant-' . Auth::id());
        } catch (\Exception $e) {
            \Log::error('Errore aggiornamento nome ospite: ' . $e->getMessage());

            return back()->with('error', 'Errore durante il salvataggio.');
        }
    }
}
