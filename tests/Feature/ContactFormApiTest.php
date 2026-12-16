<?php

use App\Models\ContactFormSubmission;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function () {
    config(['services.wordpress.api_token' => 'jeton-test']);
});

/**
 * Demande telle que l'envoie le site (inc/formulaire-contact-panel.php du thème).
 */
function demandeContact(array $remplacements = []): array
{
    $demande = [
        'form_id' => 101181,
        'reference' => 'b9d1c2a4-0000-4000-8000-000000000001',
        'visiteur' => [
            'nom' => 'Preshella',
            'prenom' => 'Rosalie',
            'email' => 'visiteur@example.com',
            'telephone' => '002482673687',
            'message' => 'Hi how much will it cost for one whole month in June please',
        ],
        'etablissement' => [
            'id_apidae' => '7317199',
            'nom' => 'Chez Véro et Bernard',
            'email' => 'hebergeur@example.com',
        ],
        'metadata' => [
            'url_page' => 'https://www.verdontourisme.com/informations/hebergement-locatif/chez-vero-et-bernard-7317199id/',
            'date_soumission' => '2026-12-14T10:00:00+01:00',
            'ip_visiteur' => '203.0.113.7',
            'user_agent' => 'Mozilla/5.0',
        ],
    ];

    return array_replace_recursive($demande, $remplacements);
}

function envoyerDemande(array $demande)
{
    return test()->withToken('jeton-test')->postJson('/api/contact-form/submit', $demande);
}

it('refuse une demande sans jeton', function () {
    $this->postJson('/api/contact-form/submit', demandeContact())->assertStatus(401);
    expect(ContactFormSubmission::count())->toBe(0);
});

it('enregistre la demande avec le message du visiteur et sa référence', function () {
    envoyerDemande(demandeContact())->assertCreated()->assertJson(['success' => true]);

    $demande = ContactFormSubmission::sole();
    expect($demande->reference)->toBe('b9d1c2a4-0000-4000-8000-000000000001')
        ->and($demande->visiteur_message)->toBe('Hi how much will it cost for one whole month in June please')
        ->and($demande->etablissement_nom)->toBe('Chez Véro et Bernard')
        ->and($demande->etablissement_email)->toBe('hebergeur@example.com')
        ->and($demande->date_soumission->format('Y-m-d H:i'))->toBe('2026-12-14 10:00');
});

it('ne crée pas de doublon quand le site renvoie la même référence', function () {
    envoyerDemande(demandeContact())->assertCreated();
    $id = ContactFormSubmission::sole()->id;

    envoyerDemande(demandeContact())->assertOk()->assertJson(['success' => true, 'doublon' => true, 'id' => $id]);

    expect(ContactFormSubmission::count())->toBe(1);
});

it('garde une demande aux champs mal formés au lieu de la refuser', function () {
    envoyerDemande(demandeContact([
        'visiteur' => ['nom' => 'Иван Петров', 'prenom' => '', 'telephone' => str_repeat('0', 80)],
        'etablissement' => ['email' => 'pas-une-adresse', 'id_apidae' => 7317199],
        'metadata' => ['url_page' => 'page sans adresse', 'date_soumission' => 'pas une date', 'user_agent' => str_repeat('a', 3000)],
    ]))->assertCreated();

    $demande = ContactFormSubmission::sole();
    expect($demande->visiteur_nom)->toBe('Иван Петров')
        ->and($demande->visiteur_prenom)->toBe('')
        ->and(mb_strlen($demande->visiteur_telephone))->toBe(50)
        ->and($demande->etablissement_email)->toBe('pas-une-adresse')
        ->and($demande->etablissement_apidae_id)->toBe('7317199')
        ->and($demande->url_page)->toBe('page sans adresse')
        ->and(mb_strlen($demande->user_agent))->toBe(1000)
        ->and($demande->date_soumission)->not->toBeNull();
});

it('accepte une demande sans message ni établissement (contact de l\'Office de tourisme)', function () {
    $demande = demandeContact(['form_id' => 52548]);
    unset($demande['visiteur']['message'], $demande['etablissement']);

    envoyerDemande($demande)->assertCreated();

    expect(ContactFormSubmission::sole())
        ->visiteur_message->toBeNull()
        ->etablissement_apidae_id->toBeNull();
});

it('refuse une requête vide (rien à enregistrer)', function () {
    envoyerDemande([])->assertStatus(422);
    expect(ContactFormSubmission::count())->toBe(0);
});

it('reconnaît au rattrapage une demande arrivée à l\'époque sans référence', function () {
    // Demande d'avant le 15/12/2026 : ni référence ni message.
    $ancienne = ContactFormSubmission::create([
        'form_id' => 101181,
        'visiteur_nom' => 'Preshella',
        'visiteur_prenom' => 'Rosalie',
        'visiteur_email' => 'visiteur@example.com',
        'etablissement_apidae_id' => '7317199',
        'date_soumission' => '2026-12-14T10:00:00+01:00',
    ]);

    // Flamingo l'a enregistrée 90 s plus tard.
    $rattrapage = demandeContact([
        'reference' => 'flamingo-4242',
        'metadata' => ['date_soumission' => '2026-12-14T10:01:30+01:00', 'rattrapage' => true],
    ]);
    envoyerDemande($rattrapage)->assertOk()->assertJson(['doublon' => true, 'id' => $ancienne->id]);
    expect(ContactFormSubmission::count())->toBe(1)
        ->and($ancienne->fresh()->reference)->toBe('flamingo-4242')
        ->and($ancienne->fresh()->visiteur_message)->toBe('Hi how much will it cost for one whole month in June please')
        ->and($ancienne->fresh()->etablissement_email)->toBe('hebergeur@example.com');

    // Relancer l'outil : reconnue directement à sa référence.
    envoyerDemande($rattrapage)->assertOk()->assertJson(['doublon' => true]);
    expect(ContactFormSubmission::count())->toBe(1);
});

it('ajoute au rattrapage une demande jamais arrivée', function () {
    ContactFormSubmission::create([
        'form_id' => 101181,
        'visiteur_nom' => 'Preshella',
        'visiteur_prenom' => 'Rosalie',
        'visiteur_email' => 'visiteur@example.com',
        'visiteur_message' => 'Première demande',
        'etablissement_apidae_id' => '7317199',
        'date_soumission' => '2026-12-14T10:00:00+01:00',
    ]);

    // Même visiteur et même établissement, mais une heure plus tard…
    envoyerDemande(demandeContact([
        'reference' => 'flamingo-1',
        'metadata' => ['date_soumission' => '2026-12-14T11:00:00+01:00', 'rattrapage' => true],
    ]))->assertCreated();

    // … ou à la même minute avec un autre message : deux demandes distinctes.
    envoyerDemande(demandeContact([
        'reference' => 'flamingo-2',
        'visiteur' => ['message' => 'Seconde demande'],
        'metadata' => ['date_soumission' => '2026-12-14T10:00:20+01:00', 'rattrapage' => true],
    ]))->assertCreated();

    expect(ContactFormSubmission::count())->toBe(3);
});

it('ne fusionne pas deux envois normaux du même visiteur (hors rattrapage)', function () {
    envoyerDemande(demandeContact())->assertCreated();
    envoyerDemande(demandeContact(['reference' => 'b9d1c2a4-0000-4000-8000-000000000002']))->assertCreated();

    expect(ContactFormSubmission::count())->toBe(2);
});
