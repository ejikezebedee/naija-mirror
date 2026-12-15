<?php

/*
 * Nigeria's 36 states and the Federal Capital Territory (SEO programme, phase 8; owner's brief of 2026-12-14: "The 36
 * states and FCT go into the existing taxonomy and stay noindex until they have real content").
 *
 * No new taxonomy: a state page (/countries/nigeria/<state>) lists the public stories tagged with that state's topics
 * (App\Support\NigerianStates). A state's topics are "<state>-state" ("imo-state") and, where that name is not taken by
 * a country the site follows, the bare name ("imo"; Niger the state is only "niger-state", because "niger" is the
 * country). Extra topics are listed under 'topics'. A page with fewer than three public stories is noindex and stays
 * out of the sitemap; it becomes indexable by itself once there is enough real reporting.
 */

return [
    'states' => [
        'abia' => ['name' => 'Abia'],
        'adamawa' => ['name' => 'Adamawa'],
        'akwa-ibom' => ['name' => 'Akwa Ibom'],
        'anambra' => ['name' => 'Anambra'],
        'bauchi' => ['name' => 'Bauchi'],
        'bayelsa' => ['name' => 'Bayelsa'],
        'benue' => ['name' => 'Benue'],
        'borno' => ['name' => 'Borno'],
        'cross-river' => ['name' => 'Cross River'],
        'delta' => ['name' => 'Delta'],
        'ebonyi' => ['name' => 'Ebonyi'],
        'edo' => ['name' => 'Edo'],
        'ekiti' => ['name' => 'Ekiti'],
        'enugu' => ['name' => 'Enugu'],
        'gombe' => ['name' => 'Gombe'],
        'imo' => ['name' => 'Imo'],
        'jigawa' => ['name' => 'Jigawa'],
        'kaduna' => ['name' => 'Kaduna'],
        'kano' => ['name' => 'Kano'],
        'katsina' => ['name' => 'Katsina'],
        'kebbi' => ['name' => 'Kebbi'],
        'kogi' => ['name' => 'Kogi'],
        'kwara' => ['name' => 'Kwara'],
        'lagos' => ['name' => 'Lagos'],
        'nasarawa' => ['name' => 'Nasarawa'],
        'niger' => ['name' => 'Niger'],
        'ogun' => ['name' => 'Ogun'],
        'ondo' => ['name' => 'Ondo'],
        'osun' => ['name' => 'Osun'],
        'oyo' => ['name' => 'Oyo'],
        'plateau' => ['name' => 'Plateau'],
        'rivers' => ['name' => 'Rivers'],
        'sokoto' => ['name' => 'Sokoto'],
        'taraba' => ['name' => 'Taraba'],
        'yobe' => ['name' => 'Yobe'],
        'zamfara' => ['name' => 'Zamfara'],
        'fct' => ['name' => 'Federal Capital Territory', 'short' => 'FCT', 'topics' => ['fct', 'abuja', 'federal-capital-territory']],
    ],
];
