<?php

use App\Livewire\Admin\ImageManager;
use App\Models\Author;
use App\Models\Image;
use App\Models\User;
use App\Services\BrochureVersionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    $this->seed(RolePermissionSeeder::class);
    $this->author = Author::create(['name' => 'Verdon Tourisme']);
    $this->admin = User::factory()->create(['approved' => true, 'approved_at' => now()]);
    $this->admin->assignRole('Super-admin');
});

/**
 * Brochure avec ses fichiers sur le disque public simulé.
 */
function brochureASupprimer(string $title, array $attributes = []): Image
{
    static $n = 0;
    $n++;
    $slug = \Illuminate\Support\Str::slug($title)."-s{$n}";
    Storage::disk('public')->put("images/{$slug}.jpg", 'couverture');
    Storage::disk('public')->put("images/thumbnails/thumb_{$slug}.jpg", 'vignette');
    Storage::disk('public')->put("pdfs/{$slug}.pdf", '%PDF');

    return Image::factory()->create(array_merge([
        'title' => $title,
        'name' => "{$slug}.pdf",
        'filename' => "{$slug}.jpg",
        'path' => "images/{$slug}.jpg",
        'url' => "images/{$slug}.jpg",
        'thumbnail_path' => "images/thumbnails/thumb_{$slug}.jpg",
        'pdf_path' => "pdfs/{$slug}.pdf",
        'author_id' => test()->author->id,
        'edition_year' => 2026,
        'is_offline' => false,
        'print_available' => true,
        'quantity_available' => 50,
        'uploaded_by' => test()->admin->id,
    ], $attributes));
}

test('la fenêtre de suppression propose la mise hors ligne avant tout', function () {
    $brochure = brochureASupprimer('Guide pratique');

    Livewire::actingAs($this->admin)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->assertSet('confirmPermanentDelete', false)
        ->assertSee('La suppression est définitive.')
        ->assertSee('Plutôt la mettre hors ligne ?')
        ->assertSee('Supprimer définitivement…');
});

test('mettre hors ligne depuis la fenêtre de suppression ne supprime rien', function () {
    $brochure = brochureASupprimer('Guide pratique');

    Livewire::actingAs($this->admin)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->call('takeOfflineInsteadOfDelete')
        ->assertHasErrors(['deleteOfflineReason' => 'required'])
        ->set('deleteOfflineReason', 'Édition épuisée, nouvelle édition en préparation')
        ->call('takeOfflineInsteadOfDelete')
        ->assertHasNoErrors()
        ->assertSet('showDeleteModal', false);

    $brochure->refresh();
    expect($brochure->trashed())->toBeFalse()
        ->and($brochure->is_offline)->toBeTrue()
        ->and($brochure->offline_reason)->toBe('Édition épuisée, nouvelle édition en préparation')
        ->and($brochure->print_available)->toBeFalse()
        ->and(Storage::disk('public')->exists($brochure->pdf_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($brochure->path))->toBeTrue();
});

test('la brochure mise hors ligne peut rester commandable', function () {
    $brochure = brochureASupprimer('Guide pratique');

    Livewire::actingAs($this->admin)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->set('deleteOfflineReason', 'Mise à jour en cours')
        ->set('deleteStopOrders', false)
        ->call('takeOfflineInsteadOfDelete')
        ->assertHasNoErrors();

    expect($brochure->fresh()->is_offline)->toBeTrue()
        ->and($brochure->fresh()->print_available)->toBeTrue();
});

test('la suppression définitive demande une seconde confirmation', function () {
    $brochure = brochureASupprimer('Guide pratique');
    $version = app(BrochureVersionService::class)->attach($brochure, brochureASupprimer('Practical guide'), 'en');

    $component = Livewire::actingAs($this->admin)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->call('deleteImage', $brochure->id)
        ->assertSet('confirmPermanentDelete', true)
        ->assertSee('Cette action ne peut pas être annulée.')
        ->assertSee('ses versions anglaise');

    expect(Image::find($brochure->id))->not->toBeNull();

    // Revenir puis confirmer
    $component->call('cancelPermanentDelete')
        ->assertSet('confirmPermanentDelete', false)
        ->call('askPermanentDelete')
        ->call('deleteImage', $brochure->id)
        ->assertSet('showDeleteModal', false);

    expect(Image::find($brochure->id))->toBeNull()
        ->and(Image::find($version->id))->toBeNull()
        ->and(Storage::disk('public')->exists($brochure->pdf_path))->toBeFalse();
});

test('déjà hors ligne : la fenêtre le dit et ne propose que la suppression', function () {
    $brochure = brochureASupprimer('Guide pratique', ['is_offline' => true, 'offline_reason' => 'Épuisée']);

    Livewire::actingAs($this->admin)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->assertSee('Cette brochure est déjà hors ligne.')
        ->assertSee('Épuisée')
        ->assertDontSee('Plutôt la mettre hors ligne ?');
});

test('seuls un administrateur ou le responsable mettent une brochure hors ligne', function () {
    $uploader = User::factory()->create(['approved' => true, 'approved_at' => now()]);
    $uploader->givePermissionTo('manage-images');
    $brochure = brochureASupprimer('Guide pratique', ['uploaded_by' => $uploader->id]);

    Livewire::actingAs($uploader)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->assertDontSee('Plutôt la mettre hors ligne ?')
        ->assertSee('demandez à un administrateur ou au responsable')
        ->set('deleteOfflineReason', 'Édition épuisée')
        ->call('takeOfflineInsteadOfDelete')
        ->assertForbidden();

    expect($brochure->fresh()->is_offline)->toBeFalse();

    $brochure->update(['responsable_id' => $uploader->id]);

    Livewire::actingAs($uploader)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->assertSee('Plutôt la mettre hors ligne ?')
        ->set('deleteOfflineReason', 'Édition épuisée')
        ->call('takeOfflineInsteadOfDelete')
        ->assertHasNoErrors();

    expect($brochure->fresh()->is_offline)->toBeTrue();
});

test('un Admin supprime une brochure qu\'il n\'a pas ajoutée', function () {
    $admin = User::factory()->create(['approved' => true, 'approved_at' => now()]);
    $admin->assignRole('Admin');
    $brochure = brochureASupprimer('Guide pratique');

    Livewire::actingAs($admin)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->assertSee('Supprimer définitivement…')
        ->call('askPermanentDelete')
        ->call('deleteImage', $brochure->id)
        ->assertHasNoErrors()
        ->assertSet('showDeleteModal', false);

    expect(Image::find($brochure->id))->toBeNull();
});

test('sans droit de suppression, la fenêtre ne mène pas à la suppression définitive', function () {
    $user = User::factory()->create(['approved' => true, 'approved_at' => now()]);
    $user->givePermissionTo('manage-images');
    $brochure = brochureASupprimer('Guide pratique', ['responsable_id' => $user->id]);

    Livewire::actingAs($user)
        ->test(ImageManager::class)
        ->call('openDeleteModal', $brochure->id)
        ->assertDontSee('Supprimer définitivement…')
        ->assertSee('Seuls un administrateur ou la personne qui a ajouté la brochure')
        ->assertSee('Plutôt la mettre hors ligne ?')
        ->call('askPermanentDelete')
        ->assertSet('confirmPermanentDelete', false)
        ->call('deleteImage', $brochure->id)
        ->assertForbidden();

    expect(Image::find($brochure->id))->not->toBeNull();
});
