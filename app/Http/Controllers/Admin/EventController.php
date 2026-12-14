<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventImage;
use App\Services\ImageService;
use App\Support\AdminNotifier;
use App\Support\EventGreetingSettings;
use App\Support\EventoTableSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EventController extends Controller
{
    protected ImageService $imageService;

    public function __construct(ImageService $imageService)
    {
        $this->imageService = $imageService;
    }

    public function index()
    {
        $request = request();
        $term = trim((string) $request->query('q', ''));
        $field = (string) $request->query('field', 'nome');
        if (!in_array($field, ['nome', 'locale', 'indirizzo', 'data'], true)) {
            $field = 'nome';
        }

        // Solo eventi attivi (passati e futuri): quelli disattivati hanno la
        // loro pagina dedicata ("Eventi disattivati").
        $events = Event::with(['user', 'participants'])
            ->where('pubblicato', 1)
            ->when($term !== '', function ($q) use ($term, $field) {
                if ($field === 'data') {
                    try {
                        $date = \Carbon\Carbon::createFromFormat('Y-m-d', $term);
                    } catch (\Throwable $e) {
                        $date = null;
                    }
                    if ($date !== null) {
                        $q->whereDate('dataevento', $date);
                    }
                    return;
                }

                $like = '%' . $term . '%';

                if ($field === 'nome') {
                    $q->where('nome', 'like', $like);
                    return;
                }

                if ($field === 'locale') {
                    // "Locale" nel DB legacy è `dove` (nome del posto)
                    $q->where('dove', 'like', $like);
                    return;
                }

                // indirizzo: cerca su via / civico / città (utile quando l'utente scrive "Marostica 9" o "Milano")
                $q->where(function ($qq) use ($like) {
                    $qq->where('via', 'like', $like)
                        ->orWhere('civico', 'like', $like)
                        ->orWhere('citta', 'like', $like);
                });
            })
            ->orderBy('dataevento', 'desc')
            ->paginate(20);

        $suspendedUpcomingCount = Event::query()
            ->where('pubblicato', 0)
            ->whereNotNull('dataevento')
            ->where('dataevento', '>=', now()->startOfDay())
            ->count();

        $activePublishedCount = Event::query()->where('pubblicato', 1)->count();

        return view('admin.events.index', compact('events', 'suspendedUpcomingCount', 'activePublishedCount'));
    }

    /**
     * JSON: eventi non pubblicati con data evento da oggi in avanti (modale «Eventi sospesi»).
     */
    public function suspendedUpcomingFutureJson()
    {
        $events = Event::query()
            ->where('pubblicato', 0)
            ->whereNotNull('dataevento')
            ->where('dataevento', '>=', now()->startOfDay())
            ->orderBy('dataevento')
            ->limit(500)
            ->get(['IDevento', 'nome', 'dataevento', 'dove', 'citta']);

        return response()->json([
            'events' => $events->map(function (Event $e) {
                $place = trim(implode(' · ', array_filter([
                    (string) ($e->dove ?? ''),
                    (string) ($e->citta ?? ''),
                ])));

                return [
                    'id' => (int) $e->IDevento,
                    'title' => (string) ($e->nome ?? ''),
                    'date' => $e->dataevento ? $e->dataevento->format('d/m/Y H:i') : '',
                    'place' => $place,
                    'edit_url' => route('admin.events.edit', $e->IDevento),
                    'show_url' => route('events.show', $e->IDevento),
                ];
            })->values(),
        ]);
    }

    /**
     * JSON: eventi pubblicati (attivi) da oggi in avanti, per modale «Eventi attivi».
     * (Il conteggio sul pulsante resta il totale attivi, senza filtro data.)
     */
    public function activePublishedJson()
    {
        $events = Event::query()
            ->where('pubblicato', 1)
            ->whereNotNull('dataevento')
            ->where('dataevento', '>=', now()->startOfDay())
            ->orderBy('dataevento')
            ->limit(500)
            ->get(['IDevento', 'nome', 'dataevento', 'dove', 'citta']);

        return response()->json([
            'events' => $events->map(function (Event $e) {
                $place = trim(implode(' · ', array_filter([
                    (string) ($e->dove ?? ''),
                    (string) ($e->citta ?? ''),
                ])));

                return [
                    'id' => (int) $e->IDevento,
                    'title' => (string) ($e->nome ?? ''),
                    'date' => $e->dataevento ? $e->dataevento->format('d/m/Y H:i') : '',
                    'place' => $place,
                    'edit_url' => route('admin.events.edit', $e->IDevento),
                    'show_url' => route('events.show', $e->IDevento),
                ];
            })->values(),
        ]);
    }

    /**
     * Calendario di un mese (di default quello corrente, con ?month=YYYY-MM-DD
     * per spostarsi a un altro mese, es. il successivo): una riga per ogni
     * giorno del mese (anche senza eventi), con i titoli degli eventi in
     * programma quel giorno (attivi e disattivati).
     */
    public function calendar(Request $request)
    {
        $refDate = $request->query('month')
            ? \Illuminate\Support\Carbon::parse((string) $request->query('month'))
            : now();

        $monthStart = $refDate->copy()->startOfMonth();
        $monthEnd = $refDate->copy()->endOfMonth();

        $events = Event::whereBetween('dataevento', [$monthStart, $monthEnd])
            ->orderBy('dataevento')
            ->get();

        $eventsByDay = $events->groupBy(fn (Event $e) => $e->date ? $e->date->format('Y-m-d') : '');

        $days = [];
        for ($day = $monthStart->copy(); $day->lte($monthEnd); $day->addDay()) {
            $days[] = [
                'date' => $day->copy(),
                'events' => $eventsByDay->get($day->format('Y-m-d'), collect()),
            ];
        }

        $prevMonth = $monthStart->copy()->subMonth()->format('Y-m-d');
        $nextMonth = $monthStart->copy()->addMonth()->format('Y-m-d');

        return view('admin.events.calendar', [
            'monthStart' => $monthStart,
            'days' => $days,
            'prevMonth' => $prevMonth,
            'nextMonth' => $nextMonth,
        ]);
    }

    /**
     * Elenco di tutti gli eventi disattivati (pubblicato=0), passati e futuri,
     * divisi in due sezioni separate. Ricerca opzionale per titolo/data/città.
     */
    public function deactivated(Request $request)
    {
        $now = now();
        $term = trim((string) $request->query('q', ''));
        $field = (string) $request->query('field', 'nome');
        if (!in_array($field, ['nome', 'citta', 'data'], true)) {
            $field = 'nome';
        }

        $applySearch = function ($query) use ($term, $field) {
            if ($term === '') {
                return;
            }

            if ($field === 'data') {
                try {
                    $date = \Carbon\Carbon::createFromFormat('Y-m-d', $term);
                } catch (\Throwable $e) {
                    $date = null;
                }
                if ($date !== null) {
                    $query->whereDate('dataevento', $date);
                }
                return;
            }

            $column = $field === 'citta' ? 'citta' : 'nome';
            $query->where($column, 'like', '%' . $term . '%');
        };

        $upcomingQuery = Event::with('user')->where('pubblicato', 0)->where('dataevento', '>=', $now);
        $applySearch($upcomingQuery);
        $upcoming = $upcomingQuery->orderBy('dataevento')->get();

        $pastQuery = Event::with('user')->where('pubblicato', 0)->where('dataevento', '<', $now);
        $applySearch($pastQuery);
        $past = $pastQuery->orderByDesc('dataevento')->get();

        return view('admin.events.deactivated', compact('upcoming', 'past', 'term', 'field'));
    }

    /**
     * Pagina stampabile con il riepilogo di tutti gli eventi di una settimana
     * (lunedì-domenica): titolo + riassunto di ciascuno. Parametro opzionale
     * ?week=YYYY-MM-DD (una data qualsiasi dentro la settimana desiderata);
     * senza parametro usa la settimana corrente.
     */
    public function weeklyPrint(Request $request)
    {
        $refDate = $request->query('week')
            ? \Illuminate\Support\Carbon::parse((string) $request->query('week'))
            : now();

        $weekStart = $refDate->copy()->startOfWeek(\Illuminate\Support\Carbon::MONDAY)->startOfDay();
        $weekEnd = $refDate->copy()->endOfWeek(\Illuminate\Support\Carbon::SUNDAY)->endOfDay();

        $events = Event::query()
            // Solo eventi pubblicati: quelli nascosti/non ancora pubblicati non devono
            // comparire nel promemoria settimanale.
            ->active()
            ->whereNotNull('dataevento')
            ->whereBetween('dataevento', [$weekStart, $weekEnd])
            ->orderBy('dataevento')
            ->get();

        $prevWeek = $weekStart->copy()->subWeek()->format('Y-m-d');
        $nextWeek = $weekStart->copy()->addWeek()->format('Y-m-d');

        // Elenco rapido (titolo + data/ora) degli eventi successivi a questa
        // settimana, solo quelli attivi: mostrato sotto "Prossimi eventi in programma".
        $upcomingEvents = Event::query()
            ->where('pubblicato', 1)
            ->whereNotNull('dataevento')
            ->where('dataevento', '>', $weekEnd)
            ->orderBy('dataevento')
            ->get();

        return view('admin.events.weekly-print', compact('events', 'weekStart', 'weekEnd', 'prevWeek', 'nextWeek', 'upcomingEvents'));
    }

    /**
     * Suggerimenti autocomplete per il box ricerca Admin Events.
     */
    public function suggestions(Request $request)
    {
        $term = trim((string) $request->query('q', ''));
        $field = (string) $request->query('field', 'nome');
        if (!in_array($field, ['nome', 'locale', 'indirizzo'], true)) {
            $field = 'nome';
        }

        if ($term === '' || mb_strlen($term, 'UTF-8') < 2) {
            return response()->json([]);
        }

        $like = '%' . $term . '%';

        if ($field === 'nome') {
            $items = Event::query()
                ->select('nome')
                ->whereNotNull('nome')
                ->where('nome', 'like', $like)
                ->distinct()
                ->orderBy('nome')
                ->limit(12)
                ->pluck('nome')
                ->map(fn ($v) => trim((string) $v))
                ->filter()
                ->values();

            return response()->json($items);
        }

        if ($field === 'locale') {
            $items = Event::query()
                ->select('dove')
                ->whereNotNull('dove')
                ->where('dove', 'like', $like)
                ->distinct()
                ->orderBy('dove')
                ->limit(12)
                ->pluck('dove')
                ->map(fn ($v) => trim((string) $v))
                ->filter()
                ->values();

            return response()->json($items);
        }

        // indirizzo: suggerisci SOLO la via (non civico/città)
        $items = Event::query()
            ->select('via')
            ->whereNotNull('via')
            ->where('via', 'like', $like)
            ->distinct()
            ->orderBy('via')
            ->limit(12)
            ->pluck('via')
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->values();

        return response()->json($items);
    }

    public function create()
    {
        return view('admin.events.create');
    }

    public function store(Request $request)
    {
        // Supporto UI con campi separati data/ora: compone `date` (datetime) che finirà in `dataevento`.
        if (!$request->filled('date') && $request->filled('date_only') && $request->filled('time_only')) {
            $request->merge([
                'date' => trim((string) $request->input('date_only')) . ' ' . trim((string) $request->input('time_only')),
            ]);
        }

        $request->merge([
            'google_album_url' => ($g = trim((string) $request->input('google_album_url', ''))) !== '' ? $g : null,
        ]);

        if ($migrationError = EventGreetingSettings::migrationGuardError($request)) {
            return back()->withErrors($migrationError)->withInput();
        }

        $validated = $request->validate([
            'title' => 'required|string|max:120',
            'incipit' => 'nullable|string|max:500',
            'description' => 'required|string|min:10',
            'date' => 'required|date|after:now',
            'city' => 'required|string|max:35',
            'venue' => 'nullable|string|max:35',
            'address' => 'required|string|max:35',
            'civico' => 'nullable|string|max:10',
            'cost' => 'nullable|numeric|min:0',
            'deadline' => 'nullable|date',
            'is_active' => 'sometimes|boolean',
            'max_participants' => 'nullable|integer|min:1',
            'allow_guests' => 'sometimes|boolean',
            'max_guests_per_user' => 'nullable|integer|min:1|max:10',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp,heic,heif|max:4096',
            'gallery_images.*' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp,heic,heif|max:10240',
            'google_album_url' => 'nullable|string|max:2048|url',
        ] + EventGreetingSettings::validationRules());

        $allowGuests = $request->boolean('allow_guests');
        $isActive = $request->has('is_active') ? 1 : 0;

        // Create event with legacy column names
        try {
            $event = Event::create(EventoTableSchema::filter([
                'nome' => $validated['title'],
                'incipit' => $validated['incipit'] ?? null,
                'descrizione' => $validated['description'],
                'dataevento' => $validated['date'],
                'citta' => $validated['city'],
                'dove' => $validated['venue'] ?? '',
                'via' => $validated['address'],
                'civico' => (string) ($validated['civico'] ?? ''),
                'costo' => $validated['cost'] ?? null,
                'numeromax' => $validated['max_participants'] ?? null,
                'id_organizzatore' => Auth::id(),
                'pubblicato' => $isActive,
                'elenco_visibile' => 0,
                'sondaggio' => '',
                'url_galleria' => (string) ($validated['google_album_url'] ?? ''),
                'datascadenza' => $validated['deadline'] ?? $validated['date'],
                'allow_guests' => $allowGuests,
                'max_guests_per_user' => $allowGuests ? ($validated['max_guests_per_user'] ?? 3) : 0,
            ] + EventGreetingSettings::payloadFromRequest($request)));
        } catch (\Throwable $e) {
            report($e);

            return back()
                ->with('error', EventoTableSchema::saveErrorMessage($e))
                ->withInput();
        }

        $event->enrollOrganizerAsParticipant();

        // Handle cover image
        if ($request->hasFile('cover_image')) {
            $coverResult = $this->imageService->uploadCoverImage(
                $request->file('cover_image'),
                $event->getKey()
            );

            if ($coverResult['success']) {
                $event->update(['immagine' => $coverResult['filename']]);
            }
        }

        // Handle gallery images
        if ($request->hasFile('gallery_images')) {
            $this->processGalleryImages($request->file('gallery_images'), $event);
        }

        return redirect()->route('home')
            ->with('success', 'Evento creato con successo!');
    }

    public function show(Event $event)
    {
        $event->load(['user', 'participants', 'comments.user', 'images']);

        return view('admin.events.show', compact('event'));
    }

    public function edit(Event $event)
    {
        $event->load('images');
        $isDuplicateDraft = $this->isDuplicateDraft($event, request());
        $editTitle = $isDuplicateDraft
            ? $this->stripDuplicateCopySuffix((string) $event->title)
            : $event->title;

        return view('admin.events.edit', compact('event', 'isDuplicateDraft', 'editTitle'));
    }

    /**
     * Crea una copia dell'evento (stessi dati e media). Le iscrizioni non vengono copiate.
     */
    public function duplicate(Event $event)
    {
        $event->load(['images' => fn ($q) => $q->orderBy('order')]);

        try {
            $newEvent = DB::transaction(function () use ($event) {
                // `datascadenza` in legacy può contenere "0000-00-00 00:00:00" che Carbon normalizza a year <= 1
                // (es. "-0001-11-30 00:00:00"), valore non inseribile in MySQL. Usiamo l'accessor `deadline` che
                // torna `null` in quei casi e facciamo fallback su `dataevento`.
                $safeDeadline = $event->deadline ?? $event->dataevento;

                return Event::create([
                    'nome' => Str::upper($event->nome) . ' (copia)',
                    'incipit' => $event->incipit,
                    'descrizione' => $event->descrizione,
                    'dataevento' => $event->dataevento,
                    'citta' => $event->citta,
                    'dove' => $event->dove ?? '',
                    'via' => $event->via,
                    'civico' => $event->civico ?? '',
                    'costo' => $event->costo,
                    'numeromax' => $event->numeromax,
                    'id_organizzatore' => $event->id_organizzatore,
                    // Sempre disattivato alla duplicazione, anche se l'originale era
                    // pubblicato: evita che la copia (con data/dettagli ancora da
                    // controllare) sia visibile a tutti prima della revisione.
                    'pubblicato' => 0,
                    'elenco_visibile' => 0,
                    'sondaggio' => $event->sondaggio ?? '',
                    'url_galleria' => $event->url_galleria ?? '',
                    'datascadenza' => $safeDeadline,
                    'allow_guests' => (bool) $event->allow_guests,
                    'max_guests_per_user' => (int) ($event->max_guests_per_user ?? 0),
                    'immagine' => null,
                    'greeting_box_enabled' => (bool) $event->greeting_box_enabled,
                    'greeting_box_duration' => (int) ($event->greeting_box_duration ?? 5),
                    'greeting_box_message' => $event->greeting_box_message,
                    'greeting_box_max_width' => (int) ($event->greeting_box_max_width ?? 420),
                    'greeting_box_border_color' => $event->greeting_box_border_color,
                    'greeting_box_bg_color' => $event->greeting_box_bg_color,
                ]);
            });
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->with('error', 'Impossibile duplicare l\'evento: ' . $e->getMessage());
        }

        $newEvent->enrollOrganizerAsParticipant();

        $this->duplicateEventCoverFiles($event, $newEvent);
        $this->duplicateEventGalleryFiles($event, $newEvent);

        session(['admin_duplicate_draft_event_id' => $newEvent->getKey()]);

        return redirect()
            ->route('admin.events.edit', [
                'event' => $newEvent,
                'duplicate_draft' => $newEvent->getKey(),
            ])
            ->with('success', 'Evento duplicato. Controlla data e dettagli, poi salva. Annulla elimina la copia.');
    }

    /**
     * Elimina una copia appena duplicata se l'admin annulla la modifica.
     */
    public function cancelDuplicate(Request $request, Event $event)
    {
        if (!$this->isDuplicateDraft($event, $request)) {
            return redirect()
                ->route('home')
                ->with('error', 'Impossibile annullare: evento non riconosciuto come copia in bozza.');
        }

        session()->forget('admin_duplicate_draft_event_id');

        DB::table('partecipa')->where('id_evento', $event->getKey())->delete();
        EventImage::where('event_id', $event->getKey())->delete();
        $this->imageService->deleteEventFolder($event->getKey());
        $event->delete();

        return redirect()
            ->route('home')
            ->with('success', 'Duplicazione annullata: la copia è stata eliminata.');
    }

    private function isDuplicateDraft(Event $event, Request $request): bool
    {
        $eventId = (int) $event->getKey();
        $fromSession = (int) session('admin_duplicate_draft_event_id') === $eventId;
        $fromQuery = (int) $request->query('duplicate_draft') === $eventId;
        $fromPost = (int) $request->input('duplicate_draft') === $eventId;
        $looksLikeCopy = Str::endsWith(Str::upper(trim((string) $event->nome)), '(COPIA)');

        return ($fromSession || $fromQuery || $fromPost) && $looksLikeCopy;
    }

    private function stripDuplicateCopySuffix(string $title): string
    {
        $trimmed = trim($title);
        $stripped = preg_replace('/\s*\(copia\)\s*$/iu', '', $trimmed);

        return trim($stripped) !== '' ? trim($stripped) : $trimmed;
    }

    public function update(Request $request, Event $event)
    {
        // Supporto UI con campi separati data/ora: compone `date` (datetime) che finirà in `dataevento`.
        if (!$request->filled('date') && $request->filled('date_only') && $request->filled('time_only')) {
            $request->merge([
                'date' => trim((string) $request->input('date_only')) . ' ' . trim((string) $request->input('time_only')),
            ]);
        }

        // Se l'utente ha selezionato un file in UI ma PHP non lo ha ricevuto, spesso è un limite di upload.
        if ($request->input('cover_image_selected') == '1' && !$request->hasFile('cover_image')) {
            return back()->with('error', 'La nuova copertina non è stata ricevuta dal server. Probabile file troppo grande o limite PHP (upload_max_filesize / post_max_size). Prova con un file più piccolo.');
        }

        $debugCover = [
            'selected_flag' => (string) $request->input('cover_image_selected', ''),
            'has_file' => $request->hasFile('cover_image'),
            'is_valid' => $request->hasFile('cover_image') ? $request->file('cover_image')->isValid() : null,
            'orig_name' => $request->hasFile('cover_image') ? $request->file('cover_image')->getClientOriginalName() : null,
            'size' => $request->hasFile('cover_image') ? $request->file('cover_image')->getSize() : null,
            'mime' => $request->hasFile('cover_image') ? $request->file('cover_image')->getMimeType() : null,
            'before_immagine' => $event->immagine,
        ];

        $request->merge([
            'google_album_url' => ($g = trim((string) $request->input('google_album_url', ''))) !== '' ? $g : null,
        ]);

        if ($migrationError = EventGreetingSettings::migrationGuardError($request)) {
            return back()->withErrors($migrationError)->withInput();
        }

        $validated = $request->validate([
            'title' => 'required|string|max:120',
            'incipit' => 'nullable|string|max:500',
            'description' => 'required|string|min:10',
            'date' => 'required|date',
            'city' => 'required|string|max:35',
            'venue' => 'nullable|string|max:35',
            'address' => 'required|string|max:35',
            'civico' => 'nullable|string|max:10',
            'cost' => 'nullable|numeric|min:0',
            'deadline' => 'nullable|date',
            'max_participants' => 'nullable|integer|min:1',
            'allow_guests' => 'sometimes|boolean',
            'max_guests_per_user' => 'nullable|integer|min:1|max:10',
            'cover_image_selected' => 'nullable|in:0,1',
            'google_album_url' => 'nullable|string|max:2048|url',
        ] + EventGreetingSettings::validationRules());

        if ($request->hasFile('cover_image')) {
            $request->validate([
                'cover_image' => 'file|image|mimes:jpeg,png,jpg,gif,webp,heic,heif|max:4096',
            ]);
        }

        if ($request->hasFile('gallery_images')) {
            $request->validate([
                'gallery_images.*' => 'file|image|mimes:jpeg,png,jpg,gif,webp,heic,heif|max:10240',
            ]);
        }

        $allowGuests = $request->boolean('allow_guests');
        $isActive = $request->has('is_active');

        $wasPastEvent = $event->is_past_event;
        $newDate = \Carbon\Carbon::parse($validated['date']);

        $isDuplicateDraft = $this->isDuplicateDraft($event, $request);

        $title = $validated['title'];
        if ($isDuplicateDraft) {
            $title = $this->stripDuplicateCopySuffix($title);
        }

        // Map to legacy columns
        $updateData = [
            'nome' => Str::upper($title),
            'incipit' => $validated['incipit'] ?? null,
            'descrizione' => $validated['description'],
            'dataevento' => $validated['date'],
            'citta' => $validated['city'],
            'dove' => $validated['venue'] ?? '',
            'via' => $validated['address'],
            'civico' => (string) ($validated['civico'] ?? ''),
            'costo' => $validated['cost'] ?? null,
            'datascadenza' => $validated['deadline'] ?? $validated['date'],
            'elenco_visibile' => 0,
            'numeromax' => $validated['max_participants'] ?? null,
            'pubblicato' => $isActive ? 1 : 0,
            'allow_guests' => $allowGuests,
            'max_guests_per_user' => $allowGuests ? ($validated['max_guests_per_user'] ?? 3) : 0,
            'url_galleria' => (string) ($validated['google_album_url'] ?? ''),
        ] + EventGreetingSettings::payloadFromRequest($request);

        // Handle cover image removal
        if ($request->has('remove_cover') && $event->immagine) {
            $this->deleteEventCover($event);
            $updateData['immagine'] = null;
            // Evita doppi tentativi di delete più avanti nello stesso request
            $event->immagine = null;
        }

        // Handle new cover image
        if ($request->hasFile('cover_image')) {
            if ($event->immagine) {
                $this->deleteEventCover($event);
            }

            $coverResult = $this->imageService->uploadCoverImage(
                $request->file('cover_image'),
                $event->getKey()
            );

            if (!$coverResult['success']) {
                return back()->with('error', 'Caricamento copertina fallito: ' . ($coverResult['error'] ?? 'errore sconosciuto'));
            }

            $updateData['immagine'] = $coverResult['filename'];
            $debugCover['uploaded_filename'] = $coverResult['filename'];
        }

        // Delete selected gallery images
        if ($request->has('delete_images')) {
            $this->deleteGalleryImages($request->delete_images);
        }

        // Add new gallery images
        if ($request->hasFile('gallery_images')) {
            $this->processGalleryImages($request->file('gallery_images'), $event);
        }

        // Homepage: pubblicato=1 e dataevento > adesso (scope upcoming).
        // Ripubblica se la nuova data è futura e: "Evento attivo" ON, oppure era concluso e ripassato al futuro,
        // oppure la data/ora è stata spostata in avanti (posticipato) rispetto a prima.
        // Non vale per una copia appena duplicata: "Evento attivo" deve restare quello che
        // l'admin ha scelto esplicitamente, anche se l'originale copiato era passato.
        $oldMoment = null;
        try {
            $oldMoment = $event->dataevento ? $event->date->copy() : null;
        } catch (\Throwable $e) {
            $oldMoment = null;
        }
        $datePostponed = $oldMoment && $newDate->gt($oldMoment);
        $republishOnHome = $newDate->gt(now()) && ($isActive || (!$isDuplicateDraft && ($wasPastEvent || $datePostponed)));
        if ($republishOnHome) {
            $updateData['pubblicato'] = 1;
            // Solo se non è stata indicata una scadenza valida usiamo la data evento come
            // fallback: se l'admin ha scelto deliberatamente una scadenza passata (es. per
            // chiudere subito le iscrizioni), va rispettata e non sovrascritta.
            try {
                \Carbon\Carbon::parse($updateData['datascadenza']);
            } catch (\Throwable $e) {
                $updateData['datascadenza'] = $newDate->format('Y-m-d H:i:s');
            }
        }

        try {
            $event->update(EventoTableSchema::filter($updateData));
        } catch (\Throwable $e) {
            report($e);

            return back()
                ->with('error', EventoTableSchema::saveErrorMessage($e))
                ->withInput();
        }
        $event->refresh();

        if ((int) session('admin_duplicate_draft_event_id') === (int) $event->getKey()) {
            session()->forget('admin_duplicate_draft_event_id');
        }

        $debugCover['after_immagine'] = $event->immagine;
        try {
            \Log::info('Admin event cover update debug', ['event_id' => $event->getKey(), 'cover' => $debugCover]);
        } catch (\Throwable $e) {
            // no-op
        }

        $successMessage = 'Evento aggiornato con successo!';
        if ($republishOnHome) {
            $successMessage = 'Evento aggiornato: la nuova data è futura, l\'evento è di nuovo pubblicato e visibile in homepage (Prossimi eventi).';
        }
        if ($request->hasFile('cover_image') && !empty($updateData['immagine'])) {
            $successMessage .= ' Copertina aggiornata (' . $event->immagine . ').';
        } elseif ($request->input('cover_image_selected') == '1') {
            $successMessage .= ' (DEBUG: copertina selezionata ma non elaborata — vedi log)';
        }

        // Usa la root della request (es. "http://localhost/excursio/public") per evitare 404 Apache
        // quando l'app è servita da una sottocartella.
        $publicUrl = rtrim($request->root(), '/') . route('events.show', $event, false);

        return redirect()->to($publicUrl)
            ->with('success', $successMessage);
    }

    public function destroy(Event $event)
    {
        $actor = Auth::user();
        if ($actor) {
            AdminNotifier::notifyEventDeleted($event, $actor);
        }

        $this->imageService->deleteEventFolder($event->getKey());
        $event->delete();

        return redirect()->route('home')
            ->with('success', 'Evento eliminato con successo!');
    }

    public function toggleStatus(Event $event)
    {
        $event->update([
            'pubblicato' => $event->pubblicato ? 0 : 1
        ]);

        $status = $event->pubblicato ? 'attivato' : 'disattivato';

        return back()->with('success', "Evento {$status} con successo!");
    }

    /**
     * Chiude/riapre manualmente le iscrizioni all'evento, indipendentemente dalla
     * scadenza impostata: chi è già iscritto resta iscritto, ma non se ne possono
     * aggiungere di nuovi.
     */
    public function toggleRegistration(Event $event)
    {
        $event->update([
            'iscrizioni_chiuse' => $event->iscrizioni_chiuse ? 0 : 1,
        ]);

        $label = $event->iscrizioni_chiuse ? 'chiuse' : 'riaperte';

        return back()->with('success', "Iscrizioni {$label} con successo!");
    }

    /**
     * Aggiorna solo il "box benvenuto" (messaggio popup su «Accedi ai dettagli»)
     * per un singolo evento, dalla pagina Eventi in programma: evita di dover
     * aprire tutta la pagina "Modifica evento" solo per questo.
     */
    public function updateGreetingBox(Request $request, Event $event)
    {
        if ($migrationError = EventGreetingSettings::migrationGuardError($request)) {
            return back()->withErrors($migrationError);
        }

        $request->validate(EventGreetingSettings::validationRules());

        $event->update(EventGreetingSettings::payloadFromRequest($request));

        return back()->with('success', 'Messaggio popup aggiornato con successo!');
    }

    /**
     * "Scelta tra due eventi": collega due eventi come alternativa l'uno all'altro
     * (non devono essere per forza nella stessa data). In home verranno proposti
     * insieme in un unico box; prevale quello con più iscritti, ma l'annullamento
     * dell'altro resta una decisione manuale dell'admin o dell'organizzatore.
     */
    public function linkChoiceEvents(Request $request)
    {
        $validated = $request->validate([
            'event_a_id' => ['required', 'integer', 'exists:evento,IDevento'],
            'event_b_id' => ['required', 'integer', 'different:event_a_id', 'exists:evento,IDevento'],
            'choice_deadline' => ['nullable', 'date'],
        ]);

        $eventA = Event::findOrFail($validated['event_a_id']);
        $eventB = Event::findOrFail($validated['event_b_id']);
        $deadline = $validated['choice_deadline'] ?? null;

        // Se uno dei due era già collegato a un terzo evento, scollega prima quello
        // (ogni evento può far parte di una sola coppia alla volta).
        foreach ([$eventA, $eventB] as $event) {
            if ($event->linked_event_id && !in_array((int) $event->linked_event_id, [$eventA->getKey(), $eventB->getKey()], true)) {
                Event::where('IDevento', $event->linked_event_id)->update(['linked_event_id' => null, 'choice_deadline' => null]);
            }
        }

        $eventA->update(['linked_event_id' => $eventB->getKey(), 'choice_deadline' => $deadline]);
        $eventB->update(['linked_event_id' => $eventA->getKey(), 'choice_deadline' => $deadline]);

        return back()->with('success', '"' . $eventA->title . '" e "' . $eventB->title . '" sono ora proposti insieme come alternativa.');
    }

    public function unlinkChoiceEvent(Event $event)
    {
        if ($event->linked_event_id) {
            Event::where('IDevento', $event->linked_event_id)->update(['linked_event_id' => null, 'choice_deadline' => null]);
        }
        $event->update(['linked_event_id' => null, 'choice_deadline' => null]);

        return back()->with('success', 'Collegamento tra i due eventi rimosso.');
    }

    private function processGalleryImages(array $images, Event $event): void
    {
        $uploadResults = $this->imageService->uploadEventImages($images, $event->getKey());

        foreach ($uploadResults as $result) {
            if ($result['success']) {
                EventImage::create([
                    'event_id' => $event->getKey(),
                    'filename' => $result['filename'],
                    'path' => $result['path'],
                    'original_name' => $result['original_name'],
                    'mime_type' => $result['mime_type'],
                    'size' => $result['size'],
                    'order' => $event->images()->count(),
                ]);
            }
        }
    }

    private function deleteGalleryImages(array $imageIds): void
    {
        $images = EventImage::whereIn('id', $imageIds)->get();

        foreach ($images as $image) {
            $this->imageService->deleteImage($image->path);
            $image->delete();
        }
    }

    private function deleteEventCover(Event $event): void
    {
        if (!$event->immagine) {
            return;
        }

        // 1) Legacy: public/upload_immagini/<filename>
        $this->imageService->deleteCoverImage($event->immagine);

        // 2) Storage: "events/<id>/<filename>" oppure path completo già salvato
        $disk = Storage::disk('public');
        if (str_contains($event->immagine, '/')) {
            $disk->delete($event->immagine);
        } else {
            $disk->delete('events/' . $event->getKey() . '/' . $event->immagine);
        }
    }

    private function duplicateEventCoverFiles(Event $source, Event $newEvent): void
    {
        if (!$source->immagine) {
            return;
        }

        $disk = Storage::disk('public');
        $uploadDir = public_path('upload_immagini');
        $legacySrc = $uploadDir . DIRECTORY_SEPARATOR . $source->immagine;

        if (!str_contains($source->immagine, '/') && is_file($legacySrc)) {
            $ext = pathinfo($source->immagine, PATHINFO_EXTENSION) ?: 'jpg';
            $newName = $newEvent->getKey() . '_' . time() . '.' . $ext;
            $legacyDest = $uploadDir . DIRECTORY_SEPARATOR . $newName;
            if (@copy($legacySrc, $legacyDest)) {
                $newEvent->update(['immagine' => $newName]);
            }

            return;
        }

        $srcRel = str_contains($source->immagine, '/')
            ? $source->immagine
            : ('events/' . $source->getKey() . '/' . $source->immagine);

        if (!$disk->exists($srcRel)) {
            return;
        }

        $disk->makeDirectory('events/' . $newEvent->getKey());
        $ext = pathinfo($srcRel, PATHINFO_EXTENSION) ?: 'jpg';
        $newFile = uniqid('', true) . '_' . time() . '.' . $ext;
        $destRel = 'events/' . $newEvent->getKey() . '/' . $newFile;

        if ($disk->copy($srcRel, $destRel)) {
            $newEvent->update(['immagine' => $newFile]);
        }
    }

    private function duplicateEventGalleryFiles(Event $source, Event $newEvent): void
    {
        $disk = Storage::disk('public');
        $disk->makeDirectory('events/' . $newEvent->getKey());

        foreach ($source->images as $index => $image) {
            if (!$disk->exists($image->path)) {
                continue;
            }

            $ext = pathinfo($image->path, PATHINFO_EXTENSION) ?: 'jpg';
            $newFilename = uniqid('', true) . '_' . time() . '.' . $ext;
            $newPath = 'events/' . $newEvent->getKey() . '/' . $newFilename;

            if (!$disk->copy($image->path, $newPath)) {
                continue;
            }

            EventImage::create([
                'event_id' => $newEvent->getKey(),
                'filename' => $newFilename,
                'path' => $newPath,
                'original_name' => $image->original_name,
                'mime_type' => $image->mime_type,
                'size' => $disk->size($newPath) ?: $image->size,
                'order' => (int) ($image->order ?? $index),
                'is_cover' => (bool) $image->is_cover,
            ]);
        }
    }
}
