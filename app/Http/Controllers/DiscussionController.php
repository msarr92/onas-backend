<?php
// app/Http/Controllers/DiscussionController.php

namespace App\Http\Controllers;

use App\Models\Discussion;
use App\Models\Tickets;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Events\MessageSent;
use App\Models\Discussions;
use Throwable;


class DiscussionController extends Controller
{
    /**
     * Récupérer les messages d'un ticket
     */
    public function index(int $ticketId): JsonResponse
{
    try {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        $ticket = Tickets::findOrFail($ticketId);

        // ✅ MÊME RÈGLE D'ACCÈS
        $profilsAutorises = ['superadmin', 'backoffice'];

        $estProprietaire = $ticket->user_id === $user->id;
        $estDlgasAssigne = $user->profil === 'dlgas'
            && (int) $ticket->dlgas_id === (int) $user->id;

        if (
            ! in_array($user->profil, $profilsAutorises)
            && ! $estProprietaire
            && ! $estDlgasAssigne
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n\'avez pas accès à la discussion de ce ticket.',
            ], 403);
        }

        $discussions = Discussions::where('ticket_id', $ticketId)
            ->with('utilisateur')
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $discussions,
        ]);
    } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
        return response()->json([
            'success' => false,
            'message' => 'Ticket introuvable.',
        ], 404);
    } catch (\Throwable $e) {
        report($e);
        return response()->json([
            'success' => false,
            'message' => 'Erreur lors du chargement des discussions.',
        ], 500);
    }
}

    /**
     * Envoyer un message
     */
    public function envoyerMessage(Request $request): JsonResponse
    {
        try {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        $validated = $request->validate([
            'ticket_id' => 'required|exists:tickets,id',
            'message' => 'required|string|max:5000',
            'type' => 'nullable|string|in:information,solution,demande_suivi,autre',
        ]);

        $ticket = Tickets::findOrFail($validated['ticket_id']);

        // MÊME RÈGLE D'ACCÈS
        $profilsAutorises = ['superadmin', 'backoffice'];

        $estProprietaire = $ticket->user_id === $user->id;
        $estDlgasAssigne = $user->profil === 'dlgas'
            && (int) $ticket->dlgas_id === (int) $user->id;

        if (
            ! in_array($user->profil, $profilsAutorises)
            && ! $estProprietaire
            && ! $estDlgasAssigne
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n\'avez pas le droit de commenter ce ticket.',
            ], 403);
        }

        // ✅ Bloquer l'envoi sur un ticket clos
        if ($ticket->statut === 'clos') {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de commenter un ticket clos.',
            ], 400);
        }

        $discussion = Discussions::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'message' => $validated['message'],
            'type' => $validated['type'] ?? 'information',
        ]);

        $discussion->load('utilisateur');

        return response()->json([
            'success' => true,
            'message' => 'Message envoyé.',
            'data' => $discussion,
        ], 201);
    } catch (ValidationException $e) {
        throw $e;
    } catch (ModelNotFoundException $e) {
        return response()->json([
            'success' => false,
            'message' => 'Ticket introuvable.',
        ], 404);
    } catch (\Throwable $e) {
        report($e);
        return response()->json([
            'success' => false,
            'message' => 'Erreur lors de l\'envoi du message.',
            'error' => $e->getMessage(),
        ], 500);
    }
    }


    // app/Http/Controllers/DiscussionController.php
    public function accepterSolution(Request $request, $discussionId): JsonResponse
    {
        try {
            $user = auth('api')->user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Non authentifié'
                ], 401);
            }

            DB::beginTransaction();

            $discussion = Discussions::findOrFail($discussionId);
            $ticket = Tickets::findOrFail($discussion->ticket_id);

            // Mettre à jour le message comme accepté
            $discussion->accepted_at = now();
            $discussion->accepted_by = $user->id;
            $discussion->save();

            // Mettre à jour le statut du ticket
            $ticket->statut = 'resolu';
            $ticket->statut_solution = 'acceptee';
            $ticket->save();

            // Créer un message d'acceptation
            $acceptMessage = Discussions::create([
                'ticket_id' => $ticket->id,
                'user_id' => $user->id,
                'message' => "✅ Solution acceptée par " . $user->prenom . " " . $user->nom,
                'type' => 'acceptation'
            ]);

            $acceptMessage->load('utilisateur');

            // Diffusion événement temps réel
            broadcast(new MessageSent($acceptMessage))->toOthers();

            DB::commit();

            // Charger les relations
            $discussion->load('acceptedBy', 'utilisateur');

            return response()->json([
                'success' => true,
                'message' => 'Solution acceptée avec succès',
                'data' => [
                    'discussion' => [
                        'id' => $discussion->id,
                        'accepted_at' => $discussion->accepted_at,
                        'accepted_by' => $discussion->accepted_by,
                        'accepted_by_name' => $discussion->acceptedBy ?
                            $discussion->acceptedBy->prenom . ' ' . $discussion->acceptedBy->nom :
                            null
                    ],
                    'ticket' => [
                        'id' => $ticket->id,
                        'statut' => $ticket->statut,
                        'statut_solution' => $ticket->statut_solution
                    ],
                    'message' => [
                        'id' => $acceptMessage->id,
                        'message' => $acceptMessage->message,
                        'type' => $acceptMessage->type,
                        'user_id' => $acceptMessage->user_id,
                        'user_nom' => $acceptMessage->utilisateur ?
                            $acceptMessage->utilisateur->prenom . ' ' . $acceptMessage->utilisateur->nom :
                            'Système',
                        'created_at' => $acceptMessage->created_at
                    ]
                ]
            ], 201);
        } catch (Throwable $e) {
            DB::rollBack();
            //\Log::error('Erreur acceptation solution', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'acceptation de la solution',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function refuserSolution(Request $request, $discussionId): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'motif' => 'required|string|max:500',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = auth('api')->user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Non authentifié'
                ], 401);
            }

            DB::beginTransaction();

            $discussion = Discussions::findOrFail($discussionId);
            $ticket = Tickets::findOrFail($discussion->ticket_id);

            // Mettre à jour le message comme refusé
            $discussion->rejected_at = now();
            $discussion->rejected_by = $user->id;
            $discussion->rejection_reason = $request->motif;
            $discussion->save();

            // Mettre à jour le statut du ticket
            $ticket->statut = 'en_cours';
            $ticket->statut_solution = 'refusee';
            $ticket->save();

            // Créer un message de refus
            $refusMessage = Discussions::create([
                'ticket_id' => $ticket->id,
                'user_id' => $user->id,
                'message' => "❌ Solution refusée par " . $user->prenom . " " . $user->nom . "\nMotif : " . $request->motif,
                'type' => 'refus'
            ]);

            $refusMessage->load('utilisateur');

            // Diffusion événement temps réel
            broadcast(new MessageSent($refusMessage))->toOthers();

            DB::commit();

            // Charger les relations
            $discussion->load('rejectedBy', 'utilisateur');

            return response()->json([
                'success' => true,
                'message' => 'Solution refusée avec succès',
                'data' => [
                    'discussion' => [
                        'id' => $discussion->id,
                        'rejected_at' => $discussion->rejected_at,
                        'rejected_by' => $discussion->rejected_by,
                        'rejected_by_name' => $discussion->rejectedBy ?
                            $discussion->rejectedBy->prenom . ' ' . $discussion->rejectedBy->nom :
                            null,
                        'rejection_reason' => $discussion->rejection_reason
                    ],
                    'ticket' => [
                        'id' => $ticket->id,
                        'statut' => $ticket->statut,
                        'statut_solution' => $ticket->statut_solution
                    ],
                    'message' => [
                        'id' => $refusMessage->id,
                        'message' => $refusMessage->message,
                        'type' => $refusMessage->type,
                        'user_id' => $refusMessage->user_id,
                        'user_nom' => $refusMessage->utilisateur ?
                            $refusMessage->utilisateur->prenom . ' ' . $refusMessage->utilisateur->nom :
                            'Système',
                        'created_at' => $refusMessage->created_at
                    ]
                ]
            ], 201);
        } catch (Throwable $e) {
            DB::rollBack();
            // \Log::error('Erreur refus solution', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du refus de la solution',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
