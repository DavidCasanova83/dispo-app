<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContactFormSubmission;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Demandes de contact envoyées par le site WordPress (Contact Form 7) :
 * formulaire « Demande d'information » des fiches établissements et contact
 * de l'Office de tourisme (thème verdon-site, inc/formulaire-contact-panel.php).
 *
 * Le panel enregistre tout message que le site a déjà envoyé à l'établissement :
 * un champ trop long est coupé, un champ mal formé (prénom vide, adresse de
 * page ou e-mail d'établissement invalide) est gardé tel quel, jamais refusé.
 * Avant le 15/12/2026, la moindre erreur de validation renvoyait une 422 et
 * la demande n'apparaissait jamais dans /admin/contact-submissions.
 *
 * Doublons : une demande porte une référence unique ; une même référence
 * renvoie la ligne existante (200, « doublon »). Pour le rattrapage depuis
 * Flamingo (metadata.rattrapage), une demande arrivée à l'époque sans
 * référence est reconnue au même visiteur, même établissement et même heure
 * à 3 minutes près ; son message et l'e-mail de l'établissement, jamais
 * transmis jusque-là, sont complétés.
 */
class ContactFormController extends Controller
{
    /** Longueur maximale de chaque champ (colonnes de contact_form_submissions). */
    private const LONGUEURS = [
        'visiteur.nom' => 255,
        'visiteur.prenom' => 255,
        'visiteur.email' => 255,
        'visiteur.telephone' => 50,
        'visiteur.message' => 10000,
        'etablissement.id_apidae' => 50,
        'etablissement.nom' => 255,
        'etablissement.email' => 255,
        'metadata.url_page' => 500,
        'metadata.ip_visiteur' => 45,
        'metadata.user_agent' => 1000,
    ];

    /** Écart toléré entre l'heure Flamingo et celle de l'envoi d'origine (rattrapage). */
    private const MINUTES_RATTRAPAGE = 3;

    /**
     * Store a new contact form submission from WordPress CF7.
     */
    public function store(Request $request): JsonResponse
    {
        Log::info('[CF7] Soumission reçue', [
            'form_id' => $request->input('form_id'),
            'reference' => $request->input('reference'),
            'ip' => $request->ip(),
            'data_keys' => array_keys($request->all()),
        ]);

        $validator = Validator::make($request->all(), [
            'form_id' => 'required|integer',
            'reference' => 'nullable|string|max:64',
            'visiteur' => 'required|array',
            'etablissement' => 'nullable|array',
            'metadata' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            Log::warning('[CF7] Validation échouée', [
                'errors' => $validator->errors()->toArray(),
                'data' => $request->except(['visiteur.message']),
            ]);

            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $request->all();
        $reference = $this->texte($data, 'reference', 64);
        $date = $this->date(data_get($data, 'metadata.date_soumission'));

        $existante = $reference !== null
            ? ContactFormSubmission::where('reference', $reference)->first()
            : null;
        if (! $existante && filter_var(data_get($data, 'metadata.rattrapage'), FILTER_VALIDATE_BOOLEAN)) {
            $existante = $this->demandeDejaRecue($data, $date);
            if ($existante) {
                // Demande arrivée à l'époque sans référence, ni message ni e-mail de
                // l'établissement (jamais transmis avant le 15/12/2026) : complétée.
                $existante->update(array_filter([
                    'reference' => $existante->reference === null ? $reference : null,
                    'visiteur_message' => blank($existante->visiteur_message) ? $this->texte($data, 'visiteur.message') : null,
                    'etablissement_email' => blank($existante->etablissement_email) ? $this->texte($data, 'etablissement.email') : null,
                ], fn ($valeur) => $valeur !== null));
            }
        }
        if ($existante) {
            return $this->doublon($existante);
        }

        try {
            $submission = ContactFormSubmission::create([
                'reference' => $reference,
                'form_id' => (int) $data['form_id'],
                // Visiteur (colonnes non nulles : chaîne vide si absent)
                'visiteur_nom' => $this->texte($data, 'visiteur.nom') ?? '',
                'visiteur_prenom' => $this->texte($data, 'visiteur.prenom') ?? '',
                'visiteur_email' => $this->texte($data, 'visiteur.email') ?? '',
                'visiteur_telephone' => $this->texte($data, 'visiteur.telephone'),
                'visiteur_message' => $this->texte($data, 'visiteur.message'),
                // Etablissement
                'etablissement_apidae_id' => $this->texte($data, 'etablissement.id_apidae'),
                'etablissement_nom' => $this->texte($data, 'etablissement.nom'),
                'etablissement_email' => $this->texte($data, 'etablissement.email'),
                // Metadata
                'url_page' => $this->texte($data, 'metadata.url_page'),
                'date_soumission' => $date,
                'ip_visiteur' => $this->texte($data, 'metadata.ip_visiteur') ?? $request->ip(),
                'user_agent' => $this->texte($data, 'metadata.user_agent') ?? mb_substr((string) $request->userAgent(), 0, 1000),
            ]);
        } catch (QueryException $e) {
            // Même référence enregistrée entre-temps (deux envois simultanés).
            $existante = $reference !== null ? ContactFormSubmission::where('reference', $reference)->first() : null;
            if ($existante) {
                return $this->doublon($existante);
            }
            Log::error('[CF7] Erreur lors de la création', [
                'error' => $e->getMessage(),
                'reference' => $reference,
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Internal server error',
            ], 500);
        }

        Log::info('[CF7] Soumission créée avec succès', [
            'id' => $submission->id,
            'form_id' => $submission->form_id,
            'reference' => $submission->reference,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Submission received successfully',
            'id' => $submission->id,
        ], 201);
    }

    /**
     * Texte d'un champ (notation pointée), sans espaces autour, coupé à sa
     * longueur maximale ; null si absent, vide ou non textuel.
     */
    private function texte(array $data, string $cle, ?int $max = null): ?string
    {
        $valeur = data_get($data, $cle);
        if (! is_scalar($valeur) || is_bool($valeur)) {
            return null;
        }
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }

        return mb_substr($valeur, 0, $max ?? self::LONGUEURS[$cle] ?? 255);
    }

    /** Date d'envoi donnée par le site (ISO 8601), sinon maintenant. */
    private function date(mixed $valeur): Carbon
    {
        if (is_string($valeur) && trim($valeur) !== '') {
            try {
                return Carbon::parse($valeur);
            } catch (\Throwable) {
                // date illisible : heure de réception
            }
        }

        return now();
    }

    /**
     * Rattrapage depuis Flamingo : la demande est-elle déjà arrivée à l'époque
     * (sans référence) ? Même e-mail, même établissement, même heure à
     * quelques minutes près, et pas de message différent.
     *
     * L'heure est comparée telle qu'Eloquent l'enregistre (heure locale de la
     * date reçue, sans conversion de fuseau), comme à l'envoi d'origine.
     */
    private function demandeDejaRecue(array $data, Carbon $date): ?ContactFormSubmission
    {
        $email = $this->texte($data, 'visiteur.email');
        if ($email === null) {
            return null;
        }
        $apidae = $this->texte($data, 'etablissement.id_apidae');
        $message = $this->texte($data, 'visiteur.message');

        return ContactFormSubmission::query()
            ->where('visiteur_email', $email)
            ->where(fn ($q) => $apidae === null
                ? $q->whereNull('etablissement_apidae_id')->orWhere('etablissement_apidae_id', '')
                : $q->where('etablissement_apidae_id', $apidae))
            ->whereBetween('date_soumission', [
                $date->copy()->subMinutes(self::MINUTES_RATTRAPAGE)->format('Y-m-d H:i:s'),
                $date->copy()->addMinutes(self::MINUTES_RATTRAPAGE)->format('Y-m-d H:i:s'),
            ])
            ->when($message !== null, fn ($q) => $q->where(fn ($q) => $q
                ->whereNull('visiteur_message')
                ->orWhere('visiteur_message', '')
                ->orWhere('visiteur_message', $message)))
            ->orderBy('id')
            ->first();
    }

    private function doublon(ContactFormSubmission $submission): JsonResponse
    {
        Log::info('[CF7] Soumission déjà enregistrée', [
            'id' => $submission->id,
            'reference' => $submission->reference,
        ]);

        return response()->json([
            'success' => true,
            'doublon' => true,
            'message' => 'Submission already received',
            'id' => $submission->id,
        ], 200);
    }
}
