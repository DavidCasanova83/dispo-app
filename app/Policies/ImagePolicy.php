<?php

namespace App\Policies;

use App\Models\Image;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ImagePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('manage-images');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Image $image): bool
    {
        return $user->hasPermissionTo('manage-images');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('manage-images');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Image $image): bool
    {
        // Admin / Super-admin, l'uploader, ou le responsable de la brochure
        return $user->hasAnyRole(['Admin', 'Super-admin'])
            || $image->uploaded_by === $user->id
            || ($image->responsable_id !== null && $image->responsable_id === $user->id);
    }

    /**
     * Mettre hors ligne / remettre en ligne (catalogue, fenêtre de suppression) :
     * Admin, Super-admin ou responsable de la brochure.
     */
    public function toggleOffline(User $user, Image $image): bool
    {
        return $user->hasAnyRole(['Admin', 'Super-admin'])
            || ($image->responsable_id !== null && $image->responsable_id === $user->id);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Image $image): bool
    {
        // Suppression définitive : Admin, Super-admin, ou la personne qui a ajouté la brochure
        return $user->hasAnyRole(['Admin', 'Super-admin']) || $image->uploaded_by === $user->id;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Image $image): bool
    {
        return $user->hasRole('Super-admin');
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Image $image): bool
    {
        return $user->hasRole('Super-admin');
    }
}
