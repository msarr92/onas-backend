<?php

namespace App\Http\Controllers;

use App\Models\Entites;
use App\Models\Notifications;
use App\Models\Tickets;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class TicketController extends Controller
{
    protected function genererNumeroTicket(): string
    {
        $lastTicket = Tickets::latest('id')->first();
        $nextNumber = $lastTicket ? $lastTicket->id + 1 : 1;

        return 'TCK-'.date('Y').'-'.str_pad($nextNumber, 5, '0', STR_PAD_LEFT);
    }

    private function genererNumeroSuivi(): string
    {
        do {
            $numero = str_pad(
                (string) random_int(0, 999999),
                6,
                '0',
                STR_PAD_LEFT
            );

        } while (
            Tickets::where('numero_suivi', $numero)->exists()
        );

        return $numero;
    }

    public function ajouterTicket(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'type' => 'required|string',
            'categorie' => 'required|string',
            'urgence' => 'required|string',
            'source_demande' => 'required|string',
            'prenom' => 'required|string',
            'nom' => 'required|string',
            'email' => 'nullable|email',
            'telephone' => 'required|string|max:20',
            'adresse' => 'required|string',
            'detail' => 'required|string',
            'element_id' => 'nullable|exists:elements,id',
            'observateur_id' => 'nullable|exists:users,id',
            'dlgas_id' => 'nullable|exists:users,id',
            'sla_ttr' => 'required|integer|min:3',
            'sous_entite_id' => 'nullable|exists:entites,id',
            'entite_id' => 'nullable|exists:entites,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Utilisateur non authentifié.',
                ], 401);
            }

            // Priorité : entite_id envoyée par le frontend > entite_id utilisateur
            $entiteId = $request->entite_id ?? $user->entite_id;

            if (! $entiteId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Aucune entité sélectionnée. Veuillez choisir une entité.',
                ], 422);
            }

            // Génération des deux numéros
            $numTicket = $this->genererNumeroTicket();
            $numeroSuivi = $this->genererNumeroSuivi();

            // Création du ticket
            $ticket = Tickets::create([
                'num_ticket' => $numTicket,
                'numero_suivi' => $numeroSuivi,

                'type' => $request->type,
                'categorie' => $request->categorie,
                'statut' => 'en_attente',
                'urgence' => $request->urgence,

                'date_ouverture' => now(),

                'sla_ttr' => $request->sla_ttr,
                'sla_started_at' => null,
                'sla_due_at' => null,

                'source_demande' => $request->source_demande,
                'prenom' => $request->prenom,
                'nom' => $request->nom,
                'email' => $request->email,
                'telephone' => $request->telephone,
                'adresse' => $request->adresse,
                'detail' => $request->detail,

                'user_id' => $user->id,
                'entite_id' => $entiteId,
                'sous_entite_id' => $request->sous_entite_id,

                'element_id' => $request->element_id,
                'observateur_id' => $request->observateur_id,
                'dlgas_id' => $request->dlgas_id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Ticket créé avec succès.',
                'data' => $ticket,
                'numero_suivi' => $ticket->numero_suivi,
            ], 201);

        } catch (Throwable $e) {

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la création du ticket.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Lister les tickets avec pagination et filtres
     */
    public function listerTickets(Request $request): JsonResponse
{
    try {
        // ============================================================
        // 1. Récupérer l'utilisateur connecté
        // ============================================================
        $user = auth('api')->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        // ============================================================
        // 2. Validation des filtres
        // ============================================================
        $validator = Validator::make($request->all(), [
            'search' => 'nullable|string|max:100',
            'num_ticket' => 'nullable|string|max:100',
            'numero_suivi' => 'nullable|string|max:6',
            'type' => 'nullable|string|max:50',
            'categorie' => 'nullable|string|max:100',
            'statut' => 'nullable|string|max:50',
            'urgence' => 'nullable|string|max:50',
            'entite_id' => 'nullable|integer|exists:entites,id',
            'element_id' => 'nullable|integer|exists:elements,id',
            'dlgas_id' => 'nullable|integer|exists:users,id',
            'date_debut' => 'nullable|date',
            'date_fin' => 'nullable|date|after_or_equal:date_debut',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Paramètres de recherche invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        // ============================================================
        // 3. Construire la requête avec les relations
        // ============================================================
        $query = Tickets::with([
            'utilisateur:id,nom,prenom,username',
            'entite:id,nom',
            'element:id,nom',
            'dlgas:id,nom,prenom,username',
        ]);

        // ============================================================
        // 4. Gestion des autorisations par profil
        // ============================================================
        $profilsAutorises = ['superadmin', 'dlgas'];
        $profil = strtolower($user->profil ?? '');

        if (! in_array($profil, $profilsAutorises, true)) {
            $entitesUtilisateur = $user->entites()
                ->pluck('entites.id')
                ->map(fn ($id) => (int) $id)
                ->toArray();

            $entitesAutorisees = [];

            foreach ($entitesUtilisateur as $entiteId) {
                $entitesAutorisees[] = $entiteId;
                $descendantes = $this->getEntitesDescendantes($entiteId);
                $entitesAutorisees = array_merge($entitesAutorisees, $descendantes);
            }

            $entitesAutorisees = array_unique(array_map('intval', $entitesAutorisees));

            if (! empty($entitesAutorisees)) {
                $query->whereIn('entite_id', $entitesAutorisees);
            } else {
                $query->where('user_id', $user->id);
            }
        }

        // ============================================================
        // 5. Application des filtres
        // ============================================================
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('num_ticket', 'ILIKE', "%{$search}%")
                    ->orWhere('numero_suivi', 'ILIKE', "%{$search}%")
                    ->orWhere('nom', 'ILIKE', "%{$search}%")
                    ->orWhere('prenom', 'ILIKE', "%{$search}%")
                    ->orWhere('telephone', 'ILIKE', "%{$search}%")
                    ->orWhere('email', 'ILIKE', "%{$search}%");
            });
        }

        if (! empty($filters['num_ticket'])) {
            $query->where('num_ticket', 'ILIKE', '%'.$filters['num_ticket'].'%');
        }

        if (! empty($filters['numero_suivi'])) {
            $query->where('numero_suivi', $filters['numero_suivi']);
        }

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['categorie'])) {
            $query->where('categorie', $filters['categorie']);
        }

        if (! empty($filters['statut'])) {
            $query->where('statut', $filters['statut']);
        }

        if (! empty($filters['urgence'])) {
            $query->where('urgence', $filters['urgence']);
        }

        if (! empty($filters['entite_id'])) {
            $query->where('entite_id', $filters['entite_id']);
        }

        if (! empty($filters['element_id'])) {
            $query->where('element_id', $filters['element_id']);
        }

        if (! empty($filters['dlgas_id'])) {
            $query->where('dlgas_id', $filters['dlgas_id']);
        }

        if (! empty($filters['date_debut'])) {
            $query->whereDate('date_ouverture', '>=', $filters['date_debut']);
        }

        if (! empty($filters['date_fin'])) {
            $query->whereDate('date_ouverture', '<=', $filters['date_fin']);
        }

        // ============================================================
        // 6. Pagination
        // ============================================================
        $perPage = (int) ($filters['per_page'] ?? 5);

        $tickets = $query
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();

        // ============================================================
        // 7. Enrichir chaque ticket avec les données SLA calculées
        //    (identiques pour TOUS les utilisateurs)
        // ============================================================
        $statutsClos = ['clos', 'cloture', 'clôturé', 'ferme', 'fermé'];

        $tickets->getCollection()->transform(function ($ticket) use ($statutsClos) {
            if ($ticket->sla_started_at && $ticket->sla_due_at) {
                $start = \Carbon\Carbon::parse($ticket->sla_started_at);
                $due = \Carbon\Carbon::parse($ticket->sla_due_at);
                $totalDuration = $due->timestamp - $start->timestamp;

                if ($totalDuration > 0) {
                    $slaArrete = in_array(strtolower($ticket->statut ?? ''), $statutsClos, true)
                        || ! is_null($ticket->sla_stopped_at);

                    // ✅ Date de calcul FIGÉE sur sla_stopped_at si arrêté
                    //    → tous les utilisateurs voient le même %
                    $dateCalcul = $slaArrete && $ticket->sla_stopped_at
                        ? \Carbon\Carbon::parse($ticket->sla_stopped_at)
                        : now();

                    $elapsedTime = max(0, $dateCalcul->timestamp - $start->timestamp);
                    $pourcentage = min(100, ($elapsedTime / $totalDuration) * 100);

                    $ticket->sla_pourcentage = round($pourcentage, 2);
                    $ticket->sla_arrete = $slaArrete;
                } else {
                    $ticket->sla_pourcentage = 0;
                    $ticket->sla_arrete = false;
                }
            } else {
                $ticket->sla_pourcentage = 0;
                $ticket->sla_arrete = false;
            }

            return $ticket;
        });

        // ============================================================
        // 8. Réponse
        // ============================================================
        return response()->json([
            'success' => true,
            'message' => 'Liste des tickets récupérée avec succès.',
            'data' => $tickets,
            'filtres' => [
                'search' => $filters['search'] ?? null,
                'type' => $filters['type'] ?? null,
                'categorie' => $filters['categorie'] ?? null,
                'statut' => $filters['statut'] ?? null,
                'urgence' => $filters['urgence'] ?? null,
                'entite_id' => $filters['entite_id'] ?? null,
                'date_debut' => $filters['date_debut'] ?? null,
                'date_fin' => $filters['date_fin'] ?? null,
            ],
        ], 200);

    } catch (\Throwable $e) {
        return response()->json([
            'success' => false,
            'message' => 'Erreur lors de la récupération des tickets.',
            'error' => $e->getMessage(),
        ], 500);
    }
}

    private function getEntitesDescendantes(int $entiteId): array
    {
        $resultat = [];

        // Récupérer les sous-entités directes
        $sousEntites = Entites::where(
            'entite_principale_id',
            $entiteId
        )->get();

        foreach ($sousEntites as $sousEntite) {

            // Ajouter l'entité
            $resultat[] = $sousEntite->id;

            // Chercher récursivement ses propres sous-entités
            $descendantes = $this->getEntitesDescendantes(
                (int) $sousEntite->id
            );

            $resultat = array_merge(
                $resultat,
                $descendantes
            );
        }

        return $resultat;
    }

    public function listerTicketsDlga(Request $request): JsonResponse
    {
        try {
            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Utilisateur non authentifié.',
                ], 401);
            }

            // Query avec relations
            $query = Tickets::with([
                'utilisateur:id,nom,prenom,username',
                'entite:id,nom',
                'element:id,nom',
                'dlgas:id,nom,prenom,username',
            ]);

            // 🔹 Si profil consultation ou DLGA → voir tickets de la même entité
            if (in_array($user->profil, ['consultation'])) {

                // Tickets assignés à cet utilisateur OU tickets de son entité
                $query->where(function ($q) use ($user) {
                    $q->where('dlgas_id', $user->id)
                        ->orWhere('entite_id', $user->entite_id);
                });
            }
            // 🔹 Superadmin → voir tous les tickets assignés aux DLGAs
            elseif ($user->profil === 'superadmin') {
                $query->whereNotNull('dlgas_id');
            }
            // 🔹 Autres profils → voir leurs tickets créés uniquement
            else {
                $query->where('user_id', $user->id);
            }

            // Pagination
            $perPage = $request->get('per_page', 5);

            $tickets = $query
                ->orderBy('created_at', 'desc')
                ->paginate($perPage);

            return response()->json([
                'success' => true,
                'message' => 'Liste des tickets récupérée avec succès.',
                'data' => $tickets,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des tickets.',
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], 500);
        }
    }

    public function ticketsRecents(Request $request): JsonResponse
    {
        try {

            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Utilisateur non authentifié.',
                ], 401);
            }

            $limit = (int) $request->get('limit', 10);

            // Limite de sécurité
            if ($limit < 1) {
                $limit = 10;
            }

            if ($limit > 50) {
                $limit = 50;
            }

            $query = Tickets::with([
                'utilisateur:id,nom,prenom,username',
                'entite:id,nom',
                'dlgas:id,nom,prenom',
            ])
                ->select([
                    'id',
                    'num_ticket',
                    'type',
                    'categorie',
                    'statut',
                    'urgence',
                    'entite_id',
                    'user_id',
                    'dlgas_id',
                    'created_at',
                ]);

            /*
            |--------------------------------------------------------------------------
            | SUPERADMIN
            |--------------------------------------------------------------------------
            */

            if ($user->profil === 'superadmin') {

                // Superadmin global
                if (! is_null($user->entite_id)) {

                    $entitesAutorisees = $this->getEntitesDescendantes($user->entite_id);

                    $query->whereIn('entite_id', $entitesAutorisees);
                }

                // sinon : accès à tous les tickets
            }

            /*
            |--------------------------------------------------------------------------
            | BACKOFFICE
            |--------------------------------------------------------------------------
            */
            elseif ($user->profil === 'backoffice') {

                $entitesAutorisees = $this->getEntitesDescendantes($user->entite_id);

                $query->whereIn('entite_id', $entitesAutorisees);
            }

            /*
            |--------------------------------------------------------------------------
            | DLGAS / CONSULTATION
            |--------------------------------------------------------------------------
            */
            elseif ($user->profil === 'consultation') {

                $query->where(function ($q) use ($user) {

                    $q->where('dlgas_id', $user->id)
                        ->orWhere('entite_id', $user->entite_id);

                });
            }

            /*
            |--------------------------------------------------------------------------
            | SELFSERVICE
            |--------------------------------------------------------------------------
            */
            else {

                $query->where('user_id', $user->id);
            }

            $tickets = $query
                ->latest('created_at')
                ->limit($limit)
                ->get();

            return response()->json([
                'success' => true,
                'message' => 'Tickets récents récupérés avec succès.',
                'data' => $tickets,
            ]);

        } catch (Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des tickets récents.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Afficher les détails d'un ticket
     */
    public function afficherTicket(int $id): JsonResponse
    {
        try {

            // ============================================================
            // 1. Utilisateur connecté
            // ============================================================

            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Utilisateur non authentifié.',
                ], 401);
            }

            $profil = strtolower($user->profil ?? '');

            // ============================================================
            // 2. Récupérer le ticket et ses relations
            // ============================================================

            $ticket = Tickets::with([
                'discussions',
                'entite',
                'element',
                'utilisateur',
                'dlgas',
                'observateur',
            ])->find($id);

            if (! $ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket introuvable.',
                ], 404);
            }

            // ============================================================
            // 3. Vérifier les droits de consultation
            // ============================================================

            $aAcces = false;

            // Super administrateur et Back-Office
            if (in_array($profil, ['superadmin', 'backoffice'], true)) {

                $aAcces = true;

            }

            // DLGAS : uniquement ses tickets affectés
            elseif ($profil === 'dlgas') {

                $aAcces = (int) $ticket->dlgas_id === (int) $user->id;

            }

            // Autres profils
            else {

                $entitesUtilisateur = $user->entites()
                    ->pluck('entites.id')
                    ->map(fn ($id) => (int) $id)
                    ->toArray();

                if (! empty($entitesUtilisateur)) {

                    $entitesAutorisees = [];

                    foreach ($entitesUtilisateur as $entiteId) {

                        $entitesAutorisees[] = $entiteId;

                        $descendantes = $this->getEntitesDescendantes(
                            $entiteId
                        );

                        $entitesAutorisees = array_merge(
                            $entitesAutorisees,
                            $descendantes
                        );
                    }

                    $entitesAutorisees = array_unique(
                        array_map('intval', $entitesAutorisees)
                    );

                    $aAcces = in_array(
                        (int) $ticket->entite_id,
                        $entitesAutorisees,
                        true
                    );

                } else {

                    // Sans entité : uniquement ses propres tickets
                    $aAcces = (int) $ticket->user_id === (int) $user->id;
                }
            }

            if (! $aAcces) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n\'avez pas accès à ce ticket.',
                ], 403);
            }

            // ============================================================
            // 4. Déterminer les droits de modification
            // ============================================================

            $estDlgasAssigne =
                $profil === 'dlgas'
                && (int) $ticket->dlgas_id === (int) $user->id;

            $estCloture = $ticket->statut === 'cloture';

            $peutModifier =
                ! $estCloture
                && (
                    in_array($profil, ['superadmin', 'backoffice'], true)
                    || $estDlgasAssigne
                );

            // ============================================================
            // 5. Réponse
            // ============================================================

            return response()->json([
                'success' => true,
                'message' => 'Ticket récupéré avec succès.',
                'data' => $ticket,
                'droits' => [
                    'peut_modifier' => $peutModifier,
                    'est_cloture' => $estCloture,
                    'est_dlgas_assigne' => $estDlgasAssigne,
                ],
            ], 200);

        } catch (\Throwable $e) {

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du chargement du ticket.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function modifierTicket(Request $request, int $id): JsonResponse
{
    try {
        // ============================================================
        // 1. Vérifier l'utilisateur connecté
        // ============================================================
        $user = auth('api')->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        $profil = strtolower($user->profil ?? '');

        // ============================================================
        // 2. Récupérer le ticket
        // ============================================================
        $ticket = Tickets::find($id);

        if (! $ticket) {
            return response()->json([
                'success' => false,
                'message' => 'Ticket non trouvé.',
            ], 404);
        }

        // ============================================================
        // 3. Définir les statuts "clos"
        // ============================================================
        $statutsClos = ['clos', 'cloture', 'clôturé', 'ferme', 'fermé'];
        $statutActuelEstClos = in_array(strtolower($ticket->statut ?? ''), $statutsClos, true);

        // ============================================================
        // 4. Vérifier les autorisations
        // ============================================================
        $estSuperAdmin = $profil === 'superadmin';
        $estBackoffice = $profil === 'backoffice';

        $estDlgasAssigne =
            $profil === 'dlgas'
            && (int) $ticket->dlgas_id === (int) $user->id;

        if (! $estSuperAdmin && ! $estBackoffice && ! $estDlgasAssigne) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n\'avez pas le droit de modifier ce ticket.',
            ], 403);
        }

        // ============================================================
        // 5. Validation des données
        // ============================================================
        $regles = [
            'type' => 'sometimes|in:declaration,reclamation',
            'categorie' => 'sometimes|string|max:100',
            'statut' => 'sometimes|string|max:50',
            'urgence' => 'sometimes|string|max:50',
            'source_demande' => 'sometimes|string|max:100',
            'prenom' => 'sometimes|string|max:100',
            'nom' => 'sometimes|string|max:100',
            'email' => 'sometimes|nullable|email',
            'telephone' => 'sometimes|string|max:20',
            'adresse' => 'sometimes|string',
            'detail' => 'sometimes|string',
            'element_id' => 'sometimes|nullable|exists:elements,id',
            'observateur_id' => 'sometimes|nullable|exists:users,id',
            'dlgas_id' => 'sometimes|nullable|exists:users,id',
        ];

        if ($estDlgasAssigne) {
            $regles = ['statut' => 'sometimes|string|max:50'];
        }

        $validator = Validator::make($request->all(), $regles);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Données invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        // ============================================================
        // 6. Si le ticket est DÉJÀ clos → on ne peut modifier QUE le statut
        //    (pour permettre la réouverture ou passage clos→ferme)
        // ============================================================
        if ($statutActuelEstClos) {
            $nouveauStatut = $data['statut'] ?? null;

            if ($nouveauStatut === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Impossible de modifier un ticket clôturé.',
                ], 403);
            }

            if ($estDlgasAssigne) {
                return response()->json([
                    'success' => false,
                    'message' => 'Impossible de modifier un ticket clôturé.',
                ], 403);
            }

            // ✅ Seul le statut peut être modifié
            $data = ['statut' => $nouveauStatut];
        }

        // ============================================================
        // 7. Gestion de l'affectation DLGAS (uniquement si non clos)
        // ============================================================
        $nouvelleAffectation = false;
        $dlgas = null;

        if (
            ! $statutActuelEstClos
            && ($estSuperAdmin || $estBackoffice)
            && array_key_exists('dlgas_id', $data)
            && $data['dlgas_id'] !== null
        ) {
            $dlgas = User::find($data['dlgas_id']);

            if (! $dlgas || strtolower($dlgas->profil ?? '') !== 'dlgas') {
                return response()->json([
                    'success' => false,
                    'message' => 'Le collaborateur sélectionné n\'a pas le profil DLGAS.',
                ], 422);
            }

            $nouvelleAffectation = (int) $ticket->dlgas_id !== (int) $dlgas->id;

            if ($nouvelleAffectation) {
                $data['statut'] = 'en_cours';

                if (! $ticket->sla_started_at) {
                    $dateDebutSla = now();
                    $data['sla_started_at'] = $dateDebutSla;
                    $data['sla_due_at'] = $dateDebutSla->copy()
                        ->addHours((int) $ticket->sla_ttr);
                }
            }
        }

        // ============================================================
        // 8. Gestion de la clôture et arrêt du SLA (ATOMIQUE)
        // ============================================================
        $nouveauStatut = $data['statut'] ?? null;
        $nouveauStatutLower = strtolower(trim($nouveauStatut ?? ''));
        $futurStatutEstClos = $nouveauStatut !== null
            && in_array($nouveauStatutLower, $statutsClos, true);

        // ✅ Si on passe à un statut clos ET que le SLA n'est pas encore arrêté
        if ($futurStatutEstClos && is_null($ticket->sla_stopped_at)) {

            // Le DLGAS ne peut pas clôturer
            if ($estDlgasAssigne) {
                return response()->json([
                    'success' => false,
                    'message' => 'La clôture du ticket doit être effectuée par le Back-Office.',
                ], 403);
            }

            // ✅ Date d'arrêt figée au moment T (identique pour tous les utilisateurs)
            $data['sla_stopped_at'] = now();
        }

        // ✅ Si on RÉOUVRE un ticket clos (sortie de statut clos) → reset sla_stopped_at
        if ($statutActuelEstClos && ! $futurStatutEstClos) {
            $data['sla_stopped_at'] = null;
        }

        // ============================================================
        // 9. Mise à jour et notification
        // ============================================================
        DB::transaction(function () use ($ticket, $data, $nouvelleAffectation, $dlgas) {
            $ticket->update($data);

            if ($nouvelleAffectation && $dlgas) {
                Notifications::create([
                    'user_id' => $dlgas->id,
                    'ticket_id' => $ticket->id,
                    'type' => 'STATUS_CHANGED',
                    'contenu' => "Bonjour {$dlgas->prenom} {$dlgas->nom}, un ticket ({$ticket->num_ticket}) vous a été assigné.",
                    'lu' => false,
                ]);
            }
        });

        // ============================================================
        // 10. Recharger le ticket et retourner
        // ============================================================
        $ticket->refresh();
        $ticket->load([
            'discussions',
            'entite',
            'element',
            'utilisateur',
            'dlgas',
            'observateur',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Ticket modifié avec succès.',
            'data' => $ticket,
        ], 200);

    } catch (\Throwable $e) {
        report($e);

        return response()->json([
            'success' => false,
            'message' => 'Erreur lors de la modification du ticket.',
            'error' => $e->getMessage(),
        ], 500);
    }
}

    public function verifierSLA(int $ticketId): JsonResponse
    {
        try {
            $ticket = Tickets::find($ticketId);

            if (! $ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket non trouvé.',
                ], 404);
            }

            // ============================================================
            // 1. Vérifier les dates du SLA
            // ============================================================
            if (! $ticket->sla_started_at || ! $ticket->sla_due_at) {
                return response()->json([
                    'success' => false,
                    'message' => 'Le SLA n\'a pas encore démarré.',
                ], 400);
            }

            $start = Carbon::parse($ticket->sla_started_at);
            $due = Carbon::parse($ticket->sla_due_at);

            $totalDuration = $due->timestamp - $start->timestamp;

            if ($totalDuration <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Les dates du SLA sont invalides.',
                ], 422);
            }

            // ============================================================
            // 2. Déterminer si le SLA est arrêté
            // ============================================================
            $statutsClos = ['clos', 'cloture', 'clôturé', 'ferme', 'fermé'];

            $slaArrete = in_array(strtolower($ticket->statut ?? ''), $statutsClos, true)
                || ! is_null($ticket->sla_stopped_at);

            // ✅ Si le ticket est clos mais sla_stopped_at est null → l'enregistrer
            if (
                in_array(strtolower($ticket->statut ?? ''), $statutsClos, true)
                && ! $ticket->sla_stopped_at
            ) {
                $ticket->sla_stopped_at = now();
                $ticket->save();
                $slaArrete = true;
            }

            // ============================================================
            // 3. Déterminer la date de calcul
            // ============================================================
            $dateCalcul = $slaArrete
                ? Carbon::parse($ticket->sla_stopped_at)
                : now();

            // ============================================================
            // 4. Calculer le pourcentage
            // ============================================================
            $elapsedTime = max(0, $dateCalcul->timestamp - $start->timestamp);
            $pourcentage = min(100, max(0, ($elapsedTime / $totalDuration) * 100));
            $pourcentage = round($pourcentage, 2);

            // ============================================================
            // 5. Transformer déclaration en réclamation (uniquement si SLA actif)
            // ============================================================
            if (
                ! $slaArrete
                && $pourcentage >= 100
                && $ticket->type === 'declaration'
            ) {
                $ticket->type = 'reclamation';
                $ticket->save();
            }

            // ============================================================
            // 6. Réponse
            // ============================================================
            return response()->json([
                'success' => true,
                'message' => $slaArrete
                    ? 'Le SLA est arrêté.'
                    : 'Vérification du SLA effectuée.',
                'data' => [
                    'ticket_id' => $ticket->id,
                    'num_ticket' => $ticket->num_ticket,
                    'numero_suivi' => $ticket->numero_suivi,
                    'type' => $ticket->type,
                    'statut' => $ticket->statut,

                    'sla_pourcentage' => $pourcentage,
                    'sla_atteint' => $pourcentage >= 100,
                    'sla_arrete' => $slaArrete,

                    'sla_started_at' => $ticket->sla_started_at,
                    'sla_due_at' => $ticket->sla_due_at,
                    'sla_stopped_at' => $ticket->sla_stopped_at,
                ],
            ], 200);

        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la vérification du SLA.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function statistiques(): JsonResponse
    {
        try {
            // ============================================================
            // 1. Total global des tickets
            // ============================================================
            $totalTickets = Tickets::count();

            // ============================================================
            // 2. Comptage global par statut
            // ============================================================
            $totalResolus = Tickets::where('statut', 'resolu')->count();

            $totalEnCours = Tickets::where('statut', 'en_cours')->count();

            $totalFermes = Tickets::where('statut', 'ferme')->count();

            // ============================================================
            // 3. Comptage global des tickets prioritaires
            // Urgence haute ou critique
            // ============================================================
            $totalHautePriorite = Tickets::whereIn('urgence', [
                'haute',
                'critique',
            ])->count();

            // ============================================================
            // 4. Calcul des pourcentages
            // Évite la division par zéro
            // ============================================================
            $pourcentage = function ($valeur) use ($totalTickets) {
                if ($totalTickets === 0) {
                    return 0;
                }

                return round(($valeur / $totalTickets) * 100, 2);
            };

            // ============================================================
            // 5. Retourner les statistiques globales
            // ============================================================
            return response()->json([
                'success' => true,
                'message' => 'Statistiques globales récupérées avec succès.',

                'data' => [
                    'total_tickets' => $totalTickets,

                    'resolus' => [
                        'total' => $totalResolus,
                        'pourcentage' => $pourcentage($totalResolus),
                    ],

                    'en_cours' => [
                        'total' => $totalEnCours,
                        'pourcentage' => $pourcentage($totalEnCours),
                    ],

                    'fermes' => [
                        'total' => $totalFermes,
                        'pourcentage' => $pourcentage($totalFermes),
                    ],

                    'haute_priorite' => [
                        'total' => $totalHautePriorite,
                        'pourcentage' => $pourcentage($totalHautePriorite),
                    ],
                ],
            ], 200);

        } catch (\Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du calcul des statistiques.',
            ], 500);
        }
    }

    public function statistiquesGenerales(): JsonResponse
    {
        try {

            $totalUsers = User::count();
            $activeUsers = User::whereNotNull('derniere_connexion')->count();

            $totalTickets = Tickets::count();
            $resolvedTickets = Tickets::where('statut', 'resolu')->count();
            $openTickets = Tickets::where('statut', 'en_attente')->count();

            $avgResolutionTime = Tickets::whereNotNull('sla_started_at')
                ->whereNotNull('updated_at')
                ->selectRaw('AVG(EXTRACT(EPOCH FROM (updated_at - sla_started_at)) / 3600) as avg_time')
                ->value('avg_time');

            $percentage = fn ($value, $total) => $total > 0 ? round(($value / $total) * 100, 2) : 0;

            return response()->json([
                'success' => true,
                'data' => [
                    'utilisateurs_actifs' => [
                        'total' => $activeUsers,
                        'pourcentage' => $percentage($activeUsers, $totalUsers),
                    ],
                    'tickets_crees' => [
                        'total' => $totalTickets,
                        'pourcentage' => 100,
                    ],
                    'tickets_resolus' => [
                        'total' => $resolvedTickets,
                        'pourcentage' => $percentage($resolvedTickets, $totalTickets),
                    ],
                    'tickets_ouverts' => [
                        'total' => $openTickets,
                        'pourcentage' => $percentage($openTickets, $totalTickets),
                    ],
                    'temps_moyen_resolution' => [
                        'valeur' => round($avgResolutionTime, 2),
                        'unite' => 'heures',
                    ],
                ],
            ]);
        } catch (Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => 'Erreur récupération statistiques',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function evolutionTickets(): JsonResponse
    {
        try {

            // Evolution par jour
            $parJour = Tickets::selectRaw("
                DATE(created_at) as date,
                COUNT(*) as tickets_crees,
                COUNT(*) FILTER (WHERE statut = 'resolu') as tickets_resolus
            ")
                ->groupBy('date')
                ->orderBy('date')
                ->get();

            // Evolution par mois
            $parMois = Tickets::selectRaw("
                DATE_TRUNC('month', created_at) as mois,
                COUNT(*) as tickets_crees,
                COUNT(*) FILTER (WHERE statut = 'resolu') as tickets_resolus
            ")
                ->groupBy('mois')
                ->orderBy('mois')
                ->get();

            // Evolution par année
            $parAnnee = Tickets::selectRaw("
                DATE_TRUNC('year', created_at) as annee,
                COUNT(*) as tickets_crees,
                COUNT(*) FILTER (WHERE statut = 'resolu') as tickets_resolus
            ")
                ->groupBy('annee')
                ->orderBy('annee')
                ->get();

            return response()->json([
                'success' => true,
                'data' => [
                    'par_jour' => $parJour,
                    'par_mois' => $parMois,
                    'par_annee' => $parAnnee,
                ],
            ]);
        } catch (Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => 'Erreur récupération évolution des tickets',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function repartitionStatuts(): JsonResponse
    {
        try {

            $totalTickets = Tickets::count();

            $enAttente = Tickets::where('statut', 'en_attente')->count();
            $enCours = Tickets::where('statut', 'en_cours')->count();
            $resolu = Tickets::where('statut', 'resolu')->count();

            $percentage = fn ($value, $total) => $total > 0 ? round(($value / $total) * 100, 2) : 0;

            return response()->json([
                'success' => true,
                'data' => [
                    'en_attente' => [
                        'total' => $enAttente,
                        'pourcentage' => $percentage($enAttente, $totalTickets),
                    ],
                    'en_cours' => [
                        'total' => $enCours,
                        'pourcentage' => $percentage($enCours, $totalTickets),
                    ],
                    'resolu' => [
                        'total' => $resolu,
                        'pourcentage' => $percentage($resolu, $totalTickets),
                    ],
                    'total_tickets' => $totalTickets,
                ],
            ]);
        } catch (Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => 'Erreur récupération répartition des statuts',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function supprimerTicket($id): JsonResponse
    {
        try {

            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Utilisateur non authentifié.',
                ], 401);
            }

            $ticket = Tickets::find($id);

            if (! $ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket introuvable.',
                ], 404);
            }

            // profils autorisés
            $profilsAutorises = ['superadmin'];

            if (! in_array($user->profil, $profilsAutorises) && $ticket->user_id != $user->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n\'avez pas l\'autorisation de supprimer ce ticket.',
                ], 403);
            }

            $ticket->delete();

            return response()->json([
                'success' => true,
                'message' => 'Ticket supprimé avec succès.',
            ]);
        } catch (Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la suppression du ticket.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function activitesRecentes(Request $request): JsonResponse
    {
        try {

            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Utilisateur non authentifié.',
                ], 401);
            }

            $limit = (int) $request->input('limit', 10);

            $limit = max(1, min($limit, 30));

            $query = Tickets::with([
                'utilisateur:id,nom,prenom',
                'entite:id,nom',
            ])
                ->select([
                    'id',
                    'num_ticket',
                    'type',
                    'statut',
                    'urgence',
                    'user_id',
                    'entite_id',
                    'created_at',
                    'updated_at',
                ]);

            /*
            |--------------------------------------------------------------------------
            | Contrôle d'accès
            |--------------------------------------------------------------------------
            */

            if ($user->profil === 'superadmin') {

                // Superadmin global
                if (! is_null($user->entite_id)) {

                    $entites = $this->getEntitesDescendantes($user->entite_id);

                    $query->whereIn('entite_id', $entites);
                }

            } elseif ($user->profil === 'backoffice') {

                $entites = $this->getEntitesDescendantes($user->entite_id);

                $query->whereIn('entite_id', $entites);

            } elseif ($user->profil === 'consultation') {

                $query->where(function ($q) use ($user) {

                    $q->where('dlgas_id', $user->id)
                        ->orWhere('entite_id', $user->entite_id);

                });

            } else {

                $query->where('user_id', $user->id);

            }

            $tickets = $query
                ->latest('updated_at')
                ->limit($limit)
                ->get();

            $activites = $tickets->map(function ($ticket) {

                return [

                    'id' => $ticket->id,

                    'type' => 'ticket',

                    'action' => match ($ticket->statut) {

                        'en_attente' => 'Ticket créé',

                        'en_cours' => 'Ticket pris en charge',

                        'resolu' => 'Ticket résolu',

                        'cloture' => 'Ticket clôturé',

                        default => 'Ticket mis à jour'
                    },

                    'ticket' => [
                        'id' => $ticket->id,
                        'numero' => $ticket->num_ticket,
                    ],

                    'utilisateur' => $ticket->utilisateur
                        ? $ticket->utilisateur->prenom.' '.$ticket->utilisateur->nom
                        : null,

                    'entite' => $ticket->entite?->nom,

                    'urgence' => $ticket->urgence,

                    'date' => $ticket->updated_at->toDateTimeString(),

                ];

            });

            return response()->json([

                'success' => true,

                'message' => 'Activités récentes récupérées avec succès.',

                'data' => $activites,

            ]);

        } catch (Throwable $e) {

            // Log::error('Erreur activitesRecentes', [

            //     'user_id' => auth('api')->id(),

            //     'message' => $e->getMessage(),

            //     'file' => $e->getFile(),

            //     'line' => $e->getLine(),

            // ]);

            return response()->json([

                'success' => false,

                'message' => 'Erreur lors de la récupération des activités.',

            ], 500);

        }
    }
}
