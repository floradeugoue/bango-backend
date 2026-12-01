<?php

// Script de génération des 100 profils camerounais et 150 posts pour Bango

$femaleFirstNames = [
    'Audrey', 'Brenda', 'Marcelle', 'Diane', 'Fabiola', 'Carine', 'Suzanne', 'Vanessa',
    'Kelly', 'Sandra', 'Christelle', 'Laetitia', 'Ornella', 'Raïssa', 'Estelle', 'Nadine',
    'Pascale', 'Sandrine', 'Gwladys', 'Ingrid', 'Gaëlle', 'Priscille', 'Syntyche', 'Valérie',
    'Danielle', 'Muriel', 'Larissa', 'Mireille', 'Josiane', 'Clarisse', 'Tatiana', 'Edith',
    'Béatrice', 'Hortense', 'Sonia', 'Chantal', 'Rosine', 'Jeanne', 'Armelle', 'Viviane',
    'Aline', 'Lydie', 'Gisèle', 'Fadimatou', 'Aïssatou', 'Aminatou', 'Maimouna', 'Hadidja',
    'Enow', 'Ngum',
];

$maleFirstNames = [
    'Yannick', 'Cedric', 'Boris', 'Steve', 'Ulrich', 'Junior', 'Christian', 'Paul',
    'Eric', 'Franck', 'Serge', 'Lionel', 'Alain', 'Thierry', 'Brice', 'Hervé',
    'Arnaud', 'Fabrice', 'Stéphane', 'Patrick', 'Guy', 'Donald', 'Dimitri', 'Gilles',
    'Rodolphe', 'Cyrille', 'Roméo', 'Wilfried', 'Bertrand', 'Yves', 'Didier', 'Gervais',
    'Kevin', 'Landry', 'Joel', 'Maxime', 'Arthur', 'Armel', 'Prosper', 'Ghislain',
    'Oumarou', 'Bello', 'Bouba', 'Mohamadou', 'Abba', 'Taku', 'Ashu', 'Tambe', 'Nfor', 'Chi',
];

$lastNames = [
    // Sawa / Littoral
    'Eboa', 'Moukoko', 'Dikalo', 'Bell', 'Mbappe', 'Manga', 'Eyoum', 'Priso', 'Soppo', 'Ekotto', 'Dina', 'Lobe', 'Kotto', 'Kouoh',
    // Beti / Centre & Sud
    'Atangana', 'Mbarga', 'Ndongo', 'Eyenga', 'Mballa', 'Ngono', 'Owona', 'Essomba', 'Onana', 'Belibi', 'Zambo', 'Biyong', 'Mengue', 'Bella', 'Abega', 'Biloa',
    // Bamiléké & Grassfields
    'Fotso', 'Kamga', 'Tagne', 'Pokam', 'Nguemo', 'Simo', 'Fotsing', 'Tchinda', 'Kuete', 'Kengne', 'Chendjou', 'Wambo', 'Defo', 'Talla', 'Fokam', 'Djeumeni',
    // Anglophone (Nord-Ouest / Sud-Ouest)
    'Nfor', 'Enow', 'Ashu', 'Tambe', 'Taku', 'Ndive', 'Agbor', 'Besong', 'Tanyi', 'Fon', 'Chi', 'Ewane', 'Njoh',
    // Grand Nord
    'Oumarou', 'Bello', 'Aminatou', 'Fadimatou', 'Bouba', 'Abba', 'Mohamadou', 'Alhadji', 'Aissatou', 'Sadjo',
];

$doualaHoods = ['Akwa', 'Bonanjo', 'Bonapriso', 'Makepe', 'Kotto', 'Deido', 'Logpom', 'Bonamoussadi', 'Bali', 'Bepanda', 'Denver', 'Ndogbong'];
$yaoundeHoods = ['Bastos', 'Biyem-Assi', 'Ngoa-Ekélé', 'Santa Barbara', 'Omnisports', 'Mendong', 'Essos', 'Odza', 'Tsinga', 'Mimboman', 'Emana', 'Koweït'];

$bios = [
    'Étudiant à Ngoa-Ekélé 🎓 Passionné de tech, d\'IA et de football ⚽',
    'Douala girl in love with fashion & food 🥘✨ Bienvenue sur mon Bango !',
    'Entrepreneur & créateur de contenu sur Yaoundé 🇨🇲 On avance toujours.',
    'Amoureux inconditionnel du poisson braisé et des couchers de soleil à Kribi 🌊',
    'Architecte d\'intérieur & passionnée de déco afro-moderne 🛋️🌿',
    'Passionné de streetwear africain et de culture urbaine camerounaise 🇨🇲🔥',
    'Pharmacienne en formation, amoureuse des livres et de musique live 🎷',
    'Développeur web à Akwa. Le code, le café et le mboa 💻☕',
    'Créatrice de mode & accessoires pagne. Rendez-vous au sommet ✨👗',
    'Footballeur du dimanche matin et analyste de comptoir le soir ⚽😂',
    'Toujours à la recherche des meilleurs restaurants et snacks du 237 🍴',
    'Vidéaste & photographe urbain à Douala. Capturer l\'âme de ma ville 📸',
    'Enseignante passionnée, engagée pour l\'éducation des jeunes filles 📚',
    'Gestionnaire de projets & amatrice de randonnée au Mont Cameroun ⛰️',
    'Artiste chanteur indépendant. Vivre de sa passion ou rien 🎤🎵',
    'Avocat stagiaire, défenseur des droits et grand amateur de jazz ⚖️',
    'Graphiste freelance & illustrateur. Je transforme vos idées en visuels 🎨',
    'Fitness enthusiast & coach bien-être. Discipline et régularité 💪🏾',
    'Commerçante à Bonamoussadi. Qualité, sourire et livraison partout 🛍️',
    'Journaliste en herbe, curieux de tout ce qui bouge au Cameroun 🎙️',
];

// Génération des 100 profils
$profiles = [];
$usedHandles = [];

for ($i = 0; $i < 100; $i++) {
    $isFemale = ($i % 2 === 0);
    $firstName = $isFemale ? $femaleFirstNames[($i / 2) % count($femaleFirstNames)] : $maleFirstNames[(int) ($i / 2) % count($maleFirstNames)];
    $lastName = $lastNames[$i % count($lastNames)];
    $fullName = "{$firstName} {$lastName}";

    $baseHandle = strtolower(preg_replace('/[^a-z0-9]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', "{$firstName}_{$lastName}")));
    $handle = $baseHandle;
    $suffix = 1;
    while (isset($usedHandles[$handle])) {
        $handle = "{$baseHandle}_{$suffix}";
        $suffix++;
    }
    $usedHandles[$handle] = true;

    $isDouala = ($i % 5 !== 0 && $i % 5 !== 3); // ~60% Douala, 40% Yaoundé
    $city = $isDouala ? 'Douala' : 'Yaoundé';
    $citySlug = $isDouala ? 'douala' : 'yaounde';
    $hood = $isDouala ? $doualaHoods[$i % count($doualaHoods)] : $yaoundeHoods[$i % count($yaoundeHoods)];

    $seed = urlencode($handle);
    $avatar = "https://api.dicebear.com/9.x/adventurer/png?seed={$seed}&size=400&backgroundColor=b6e3f4,c0aede,d1d4f9,ffd5dc,ffdfbf";
    $bio = $bios[$i % count($bios)].' · Studio BANGO';

    $profiles[] = [
        'index' => $i + 1,
        'email' => "user{$i}_bango@bangoapp.com",
        'name' => $fullName,
        'display_name' => $fullName,
        'handle' => $handle,
        'gender' => $isFemale ? 'F' : 'M',
        'city' => $city,
        'city_slug' => $citySlug,
        'neighbourhood' => $hood,
        'bio' => $bio,
        'avatar_url' => $avatar,
        'phone' => null,
        'is_house_account' => true,
        'studio_theme' => 'vie_de_quartier',
        'is_verified' => false,
        'badge' => 'none',
    ];
}

file_put_contents(__DIR__.'/bango_community_profiles.json', json_encode($profiles, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo 'Generated '.count($profiles)." community profiles.\n";
