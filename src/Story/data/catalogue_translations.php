<?php

declare(strict_types=1);

/*
 * Traductions de démo du catalogue (ADR 0006 § 9), lues par CategoryStory et ProductStory.
 *
 * - `categories` : slug français => langue => ['name', 'slug', 'description'] ;
 * - `products` : nom français => langue => ['name', 'description', 'provenance' (seulement si le produit français en a une)].
 *
 * Langues : en, es, nl. Les slugs sont écrits en clair (format `^[a-z0-9]+(-[a-z0-9]+)*$`, uniques par langue,
 * jamais égaux au slug français d'une autre catégorie : ADR 0006 § 6). Un test vérifie ces règles et la complétude.
 */

// Provenances récurrentes.
$mirecourt = ['en' => 'Mirecourt, France', 'es' => 'Mirecourt, Francia', 'nl' => 'Mirecourt, Frankrijk'];
$cremone = ['en' => 'Cremona, Italy', 'es' => 'Cremona, Italia', 'nl' => 'Cremona, Italië'];
$markneukirchen = ['en' => 'Markneukirchen, Germany', 'es' => 'Markneukirchen, Alemania', 'nl' => 'Markneukirchen, Duitsland'];
$mittenwald = ['en' => 'Mittenwald, Germany', 'es' => 'Mittenwald, Alemania', 'nl' => 'Mittenwald, Duitsland'];
$venise = ['en' => 'Venice, Italy', 'es' => 'Venecia, Italia', 'nl' => 'Venetië, Italië'];
$paris = ['en' => 'Paris, France', 'es' => 'París, Francia', 'nl' => 'Parijs, Frankrijk'];
$partenaire = ['en' => 'Partner workshop, Germany', 'es' => 'Taller asociado, Alemania', 'nl' => 'Partnerwerkplaats, Duitsland'];

return [
    'categories' => [
        'violon' => [
            'en' => ['name' => 'Violin', 'slug' => 'violin', 'description' => 'Violins, bows, strings, cases and accessories for the violinist.'],
            'es' => ['name' => 'Violín', 'slug' => 'violin', 'description' => 'Violines, arcos, cuerdas, estuches y accesorios para el violinista.'],
            'nl' => ['name' => 'Viool', 'slug' => 'viool', 'description' => 'Violen, strijkstokken, snaren, koffers en accessoires voor de violist.'],
        ],
        'violons' => [
            'en' => ['name' => 'Violins', 'slug' => 'violins', 'description' => 'From the student instrument to the antique Cremonese violin.'],
            'es' => ['name' => 'Violines', 'slug' => 'violines', 'description' => 'Del instrumento de estudio al violín antiguo cremonés.'],
            'nl' => ['name' => 'Violen', 'slug' => 'violen', 'description' => 'Van het studie-instrument tot de antieke Cremonese viool.'],
        ],
        'archets-violon' => [
            'en' => ['name' => 'Violin bows', 'slug' => 'violin-bows', 'description' => 'Carbon fibre and pernambuco bows, including period pieces.'],
            'es' => ['name' => 'Arcos de violín', 'slug' => 'arcos-de-violin', 'description' => 'Arcos de fibra de carbono y de pernambuco, y piezas de época.'],
            'nl' => ['name' => 'Vioolstrijkstokken', 'slug' => 'vioolstrijkstokken', 'description' => 'Strijkstokken van koolstofvezel en pernambuco, ook stukken uit vroegere tijden.'],
        ],
        'cordes-violon' => [
            'en' => ['name' => 'Violin strings', 'slug' => 'violin-strings', 'description' => 'Gut, synthetic and steel strings in every tension.'],
            'es' => ['name' => 'Cuerdas de violín', 'slug' => 'cuerdas-de-violin', 'description' => 'Cuerdas de tripa, sintéticas y de acero, en todas las tensiones.'],
            'nl' => ['name' => 'Vioolsnaren', 'slug' => 'vioolsnaren', 'description' => 'Darm-, synthetische en stalen snaren in alle spanningen.'],
        ],
        'etuis-violon' => [
            'en' => ['name' => 'Violin cases', 'slug' => 'violin-cases', 'description' => 'Rigid cases, contoured cases and soft covers to protect your violin.'],
            'es' => ['name' => 'Estuches de violín', 'slug' => 'estuches-de-violin', 'description' => 'Estuches rígidos, de contorno y fundas blandas para proteger su violín.'],
            'nl' => ['name' => 'Vioolkoffers', 'slug' => 'vioolkoffers', 'description' => 'Harde koffers, vormkoffers en zachte hoezen om uw viool te beschermen.'],
        ],
        'accessoires-violon' => [
            'en' => ['name' => 'Violin accessories', 'slug' => 'violin-accessories', 'description' => 'Chinrests, shoulder rests, mutes and bridges.'],
            'es' => ['name' => 'Accesorios para violín', 'slug' => 'accesorios-para-violin', 'description' => 'Mentoneras, hombreras, sordinas y puentes.'],
            'nl' => ['name' => 'Vioolaccessoires', 'slug' => 'vioolaccessoires', 'description' => 'Kinhouders, schoudersteunen, dempers en kammen.'],
        ],
        'violoncelle' => [
            'en' => ['name' => 'Cello', 'slug' => 'cello', 'description' => 'Cellos, bows, strings, cases and accessories for the cellist.'],
            'es' => ['name' => 'Violonchelo', 'slug' => 'violonchelo', 'description' => 'Violonchelos, arcos, cuerdas, fundas y accesorios para el violonchelista.'],
            'nl' => ['name' => 'Cello', 'slug' => 'cello', 'description' => 'Cello\'s, strijkstokken, snaren, koffers en accessoires voor de cellist.'],
        ],
        'violoncelles' => [
            'en' => ['name' => 'Cellos', 'slug' => 'cellos', 'description' => 'From the student cello to the antique Venetian instrument.'],
            'es' => ['name' => 'Violonchelos', 'slug' => 'violonchelos', 'description' => 'Del violonchelo de estudio al instrumento antiguo veneciano.'],
            'nl' => ['name' => 'Cello\'s', 'slug' => 'cellos', 'description' => 'Van de studiecello tot het antieke Venetiaanse instrument.'],
        ],
        'archets-violoncelle' => [
            'en' => ['name' => 'Cello bows', 'slug' => 'cello-bows', 'description' => 'Carbon fibre and pernambuco bows, up to soloist bows.'],
            'es' => ['name' => 'Arcos de violonchelo', 'slug' => 'arcos-de-violonchelo', 'description' => 'Arcos de fibra de carbono y de pernambuco, hasta arcos de solista.'],
            'nl' => ['name' => 'Cellostrijkstokken', 'slug' => 'cellostrijkstokken', 'description' => 'Strijkstokken van koolstofvezel en pernambuco, tot solistenstokken toe.'],
        ],
        'cordes-violoncelle' => [
            'en' => ['name' => 'Cello strings', 'slug' => 'cello-strings', 'description' => 'Wound metal, synthetic and gut strings.'],
            'es' => ['name' => 'Cuerdas de violonchelo', 'slug' => 'cuerdas-de-violonchelo', 'description' => 'Cuerdas de metal entorchado, sintéticas y de tripa.'],
            'nl' => ['name' => 'Cellosnaren', 'slug' => 'cellosnaren', 'description' => 'Omwonden metalen, synthetische en darmsnaren.'],
        ],
        'etuis-violoncelle' => [
            'en' => ['name' => 'Cello cases and covers', 'slug' => 'cello-cases-and-covers', 'description' => 'Padded covers and rigid cases for transporting your cello.'],
            'es' => ['name' => 'Fundas y estuches de violonchelo', 'slug' => 'fundas-y-estuches-de-violonchelo', 'description' => 'Fundas acolchadas y estuches rígidos para transportar su violonchelo.'],
            'nl' => ['name' => 'Cellokoffers en -hoezen', 'slug' => 'cellokoffers-en-hoezen', 'description' => 'Gevoerde hoezen en harde koffers om uw cello te vervoeren.'],
        ],
        'accessoires-violoncelle' => [
            'en' => ['name' => 'Cello accessories', 'slug' => 'cello-accessories', 'description' => 'Endpins, endpin stops, bridges and mutes.'],
            'es' => ['name' => 'Accesorios para violonchelo', 'slug' => 'accesorios-para-violonchelo', 'description' => 'Picas, topes de pica, puentes y sordinas.'],
            'nl' => ['name' => 'Celloaccessoires', 'slug' => 'celloaccessoires', 'description' => 'Stekels, stekelhouders, kammen en dempers.'],
        ],
        'entretien-divers' => [
            'en' => ['name' => 'Instrument care and accessories', 'slug' => 'instrument-care-and-accessories', 'description' => 'Rosin, care products, tuners and metronomes.'],
            'es' => ['name' => 'Mantenimiento y accesorios', 'slug' => 'mantenimiento-y-accesorios', 'description' => 'Colofonia, productos de mantenimiento, afinadores y metrónomos.'],
            'nl' => ['name' => 'Onderhoud en diversen', 'slug' => 'onderhoud-en-diversen', 'description' => 'Hars, onderhoudsproducten, stemapparaten en metronomen.'],
        ],
        'colophanes' => [
            'en' => ['name' => 'Rosin', 'slug' => 'rosin', 'description' => 'Light and dark rosins for violin and cello.'],
            'es' => ['name' => 'Colofonias', 'slug' => 'colofonias', 'description' => 'Colofonias claras y oscuras para violín y violonchelo.'],
            'nl' => ['name' => 'Hars', 'slug' => 'hars', 'description' => 'Lichte en donkere hars voor viool en cello.'],
        ],
        'entretien-nettoyage' => [
            'en' => ['name' => 'Care and cleaning', 'slug' => 'care-and-cleaning', 'description' => 'Everything needed to keep varnish, wood and strings in good condition.'],
            'es' => ['name' => 'Mantenimiento y limpieza', 'slug' => 'mantenimiento-y-limpieza', 'description' => 'Todo lo necesario para conservar en buen estado el barniz, la madera y las cuerdas.'],
            'nl' => ['name' => 'Onderhoud en reiniging', 'slug' => 'onderhoud-en-reiniging', 'description' => 'Alles om vernis, hout en snaren in goede staat te houden.'],
        ],
        'accordeurs-metronomes' => [
            'en' => ['name' => 'Tuners and metronomes', 'slug' => 'tuners-and-metronomes', 'description' => 'Clip-on tuners and mechanical or digital metronomes.'],
            'es' => ['name' => 'Afinadores y metrónomos', 'slug' => 'afinadores-y-metronomos', 'description' => 'Afinadores de pinza y metrónomos mecánicos o digitales.'],
            'nl' => ['name' => 'Stemmers en metronomen', 'slug' => 'stemmers-en-metronomen', 'description' => 'Klemstemmers en mechanische of digitale metronomen.'],
        ],
    ],

    'products' => [
        // --- Violons ---
        'Violon d\'étude 4/4 Mirecourt' => [
            'en' => ['name' => 'Mirecourt 4/4 student violin', 'description' => 'Student violin in spruce and maple, fitted with synthetic strings. Ideal for the first years of study.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Violín de estudio 4/4 de Mirecourt', 'description' => 'Violín de estudio de abeto y arce, montado con cuerdas sintéticas. Ideal para los primeros años de aprendizaje.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Studieviool 4/4 uit Mirecourt', 'description' => 'Studieviool van vurenhout en esdoorn, bespannen met synthetische snaren. Ideaal voor de eerste studiejaren.', 'provenance' => $mirecourt['nl']],
        ],
        'Violon d\'orchestre « Cantabile »' => [
            'en' => ['name' => '“Cantabile” orchestral violin', 'description' => 'Higher-grade instrument with an oil varnish, a round tone and carefully balanced projection.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Violín de orquesta «Cantabile»', 'description' => 'Instrumento de gama superior, con barniz al aceite, sonoridad redonda y proyección cuidada.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Orkestviool "Cantabile"', 'description' => 'Instrument van een hogere klasse met olievernis, een ronde klank en verzorgde projectie.', 'provenance' => $mirecourt['nl']],
        ],
        'Violon de concert Matteo Ruggeri' => [
            'en' => ['name' => 'Matteo Ruggeri concert violin', 'description' => 'Handmade violin by a master luthier, with a mountain spruce top and an amber varnish in the old style.', 'provenance' => $cremone['en']],
            'es' => ['name' => 'Violín de concierto Matteo Ruggeri', 'description' => 'Violín de luthier hecho a mano, tapa de abeto de montaña y barniz ámbar a la antigua usanza.', 'provenance' => $cremone['es']],
            'nl' => ['name' => 'Concertviool Matteo Ruggeri', 'description' => 'Handgemaakte viool van een meestervioolbouwer, met een bovenblad van bergsparrenhout en amberkleurige olievernis.', 'provenance' => $cremone['nl']],
        ],
        'Violon ancien école crémonaise, 1742' => [
            'en' => ['name' => 'Antique violin, Cremonese school, 1742', 'description' => 'Rare 18th-century violin, with its original varnish partly preserved, appraised and supplied with its certificate of authenticity.', 'provenance' => $cremone['en']],
            'es' => ['name' => 'Violín antiguo de la escuela cremonesa, 1742', 'description' => 'Violín raro del siglo XVIII, con el barniz original parcialmente conservado, peritado y acompañado de su certificado de autenticidad.', 'provenance' => $cremone['es']],
            'nl' => ['name' => 'Antieke viool, Cremonese school, 1742', 'description' => 'Zeldzame viool uit de 18e eeuw, met gedeeltelijk bewaard origineel vernis, getaxeerd en geleverd met certificaat van echtheid.', 'provenance' => $cremone['nl']],
        ],

        // --- Archets de violon ---
        'Archet de violon en fibre de carbone' => [
            'en' => ['name' => 'Carbon fibre violin bow', 'description' => 'Sturdy, stable bow with white horsehair, ideal for students.', 'provenance' => $partenaire['en']],
            'es' => ['name' => 'Arco de violín de fibra de carbono', 'description' => 'Arco robusto y estable, con cerdas de caballo blancas, ideal para alumnos.', 'provenance' => $partenaire['es']],
            'nl' => ['name' => 'Vioolstrijkstok van koolstofvezel', 'description' => 'Robuuste en stabiele strijkstok met wit paardenhaar, ideaal voor leerlingen.', 'provenance' => $partenaire['nl']],
        ],
        'Archet de violon pernambouc' => [
            'en' => ['name' => 'Pernambuco violin bow', 'description' => 'Octagonal pernambuco stick, with an ebony and nickel silver frog.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Arco de violín de pernambuco', 'description' => 'Caña octogonal de pernambuco, talón de ébano y alpaca.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Vioolstrijkstok van pernambuco', 'description' => 'Achthoekige stok van pernambuco, met een ebbenhouten slof en nieuwzilveren beslag.', 'provenance' => $mirecourt['nl']],
        ],
        'Archet de violon argent et imitation écaille' => [
            'en' => ['name' => 'Violin bow with silver-mounted imitation-tortoiseshell frog', 'description' => 'Soloist\'s bow with a silver-mounted imitation-tortoiseshell frog and remarkable balance.', 'provenance' => $markneukirchen['en']],
            'es' => ['name' => 'Arco de violín con nuez de imitación de carey montada en plata', 'description' => 'Arco de solista con nuez de imitación de carey montada en plata y equilibrio notable.', 'provenance' => $markneukirchen['es']],
            'nl' => ['name' => 'Vioolstrijkstok met zilver gemonteerde schildpadimitatieslof', 'description' => 'Solistenstok met een zilver gemonteerde schildpadimitatieslof en een opmerkelijke balans.', 'provenance' => $markneukirchen['nl']],
        ],
        'Archet de violon d\'époque, vers 1880' => [
            'en' => ['name' => 'Period violin bow, c. 1880', 'description' => 'French bow of the Mirecourt school, in beautifully flamed pernambuco, with an expert\'s certificate.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Arco de violín de época, hacia 1880', 'description' => 'Arco francés de la escuela de Mirecourt, de pernambuco de hermosa veta, con certificado de experto.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Antieke vioolstrijkstok, omstreeks 1880', 'description' => 'Franse strijkstok van de school van Mirecourt, van pernambuco met een mooie vlam, met expertisecertificaat.', 'provenance' => $mirecourt['nl']],
        ],

        // --- Cordes de violon ---
        'Jeu de cordes de violon, boyau filé' => [
            'en' => ['name' => 'Violin string set, wound gut', 'description' => 'Complete E-A-D-G set with a warm, deep tone.'],
            'es' => ['name' => 'Juego de cuerdas de violín, tripa entorchada', 'description' => 'Juego completo mi-la-re-sol, timbre cálido y profundo.'],
            'nl' => ['name' => 'Set vioolsnaren, omwonden darm', 'description' => 'Complete set e-a-d-g met een warme, diepe klank.'],
        ],
        'Jeu de cordes de violon synthétiques' => [
            'en' => ['name' => 'Synthetic violin string set', 'description' => 'Strings that hold their tuning, with a tone close to gut.'],
            'es' => ['name' => 'Juego de cuerdas de violín sintéticas', 'description' => 'Cuerdas estables en la afinación, con una sonoridad cercana a la tripa.'],
            'nl' => ['name' => 'Set synthetische vioolsnaren', 'description' => 'Stemvaste snaren met een klank die dicht bij darm komt.'],
        ],
        'Corde de mi en acier, tension moyenne' => [
            'en' => ['name' => 'Steel E string, medium tension', 'description' => 'Bright E string with a fast response.'],
            'es' => ['name' => 'Cuerda de mi de acero, tensión media', 'description' => 'Cuerda de mi brillante, de respuesta rápida.'],
            'nl' => ['name' => 'Stalen e-snaar, gemiddelde spanning', 'description' => 'Heldere e-snaar met een snelle aanspraak.'],
        ],
        'Jeu de cordes de violon, tension forte' => [
            'en' => ['name' => 'Violin string set, high tension', 'description' => 'For powerful instruments, with increased projection.'],
            'es' => ['name' => 'Juego de cuerdas de violín, tensión fuerte', 'description' => 'Para instrumentos potentes, con mayor proyección.'],
            'nl' => ['name' => 'Set vioolsnaren, hoge spanning', 'description' => 'Voor krachtige instrumenten, met meer projectie.'],
        ],

        // --- Étuis de violon ---
        'Étui de violon rectangulaire 4/4' => [
            'en' => ['name' => 'Rectangular 4/4 violin case', 'description' => 'Rigid case in thermoformed foam, with two bow holders and a hygrometer.'],
            'es' => ['name' => 'Estuche rectangular de violín 4/4', 'description' => 'Estuche rígido de espuma termoformada, con dos portaarcos e higrómetro.'],
            'nl' => ['name' => 'Rechthoekige vioolkoffer 4/4', 'description' => 'Harde koffer van thermogevormd schuim, met twee strijkstokhouders en een hygrometer.'],
        ],
        'Étui de violon contour' => [
            'en' => ['name' => 'Contoured violin case', 'description' => 'Lightweight violin-shaped case with straps that convert it into a backpack.'],
            'es' => ['name' => 'Estuche de violín de contorno', 'description' => 'Estuche ligero con forma de violín, con correas regulables para llevarlo como mochila.'],
            'nl' => ['name' => 'Vormkoffer voor viool', 'description' => 'Lichte koffer in vioolvorm, met verstelbare banden om hem als rugzak te dragen.'],
        ],
        'Étui de violon en bois gainé' => [
            'en' => ['name' => 'Leather-covered wooden violin case', 'description' => 'Luthier\'s case in leather-covered plywood, with a velvet lining.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Estuche de violín de madera forrado', 'description' => 'Estuche de luthier de contrachapado forrado de cuero, con interior de terciopelo.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Houten vioolkoffer met lederen bekleding', 'description' => 'Koffer van vioolbouwerskwaliteit, van met leer bekleed multiplex, met fluwelen voering.', 'provenance' => $mirecourt['nl']],
        ],
        'Housse souple pour violon' => [
            'en' => ['name' => 'Soft violin cover', 'description' => 'Padded cover with shoulder straps.'],
            'es' => ['name' => 'Funda blanda para violín', 'description' => 'Funda acolchada con correas.'],
            'nl' => ['name' => 'Zachte hoes voor viool', 'description' => 'Gevoerde hoes met schouderbanden.'],
        ],

        // --- Accessoires de violon ---
        'Mentonnière en ébène' => [
            'en' => ['name' => 'Ebony chinrest', 'description' => 'Polished ebony chinrest, Guarneri model.'],
            'es' => ['name' => 'Mentonera de ébano', 'description' => 'Mentonera de ébano pulido, modelo Guarneri.'],
            'nl' => ['name' => 'Kinhouder van ebbenhout', 'description' => 'Gepolijste kinhouder van ebbenhout, model Guarneri.'],
        ],
        'Cale-épaule réglable' => [
            'en' => ['name' => 'Adjustable shoulder rest', 'description' => 'Ergonomic shoulder rest with adjustable height.'],
            'es' => ['name' => 'Hombrera regulable', 'description' => 'Hombrera ergonómica de altura ajustable.'],
            'nl' => ['name' => 'Verstelbare schoudersteun', 'description' => 'Ergonomische schoudersteun met instelbare hoogte.'],
        ],
        'Sourdine en caoutchouc' => [
            'en' => ['name' => 'Rubber mute', 'description' => 'Practice mute for quiet playing.'],
            'es' => ['name' => 'Sordina de caucho', 'description' => 'Sordina de estudio para tocar con discreción.'],
            'nl' => ['name' => 'Rubberen demper', 'description' => 'Studiedemper om discreet te kunnen studeren.'],
        ],
        'Chevalet de violon en érable de Mirecourt' => [
            'en' => ['name' => 'Mirecourt maple violin bridge', 'description' => 'Hand-cut bridge, ready to be fitted.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Puente de violín de arce de Mirecourt', 'description' => 'Puente tallado a mano, listo para adaptar.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Vioolkam van Mirecourt-esdoorn', 'description' => 'Met de hand gesneden kam, klaar om aan te passen.', 'provenance' => $mirecourt['nl']],
        ],

        // --- Violoncelles ---
        'Violoncelle d\'étude 4/4' => [
            'en' => ['name' => '4/4 student cello', 'description' => 'Student cello in maple and spruce, supplied with a properly fitted bridge.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Violonchelo de estudio 4/4', 'description' => 'Violonchelo de estudio de arce y abeto, con el puente ya ajustado.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Studiocello 4/4', 'description' => 'Studiecello van esdoorn en vurenhout, geleverd met een passend gemaakte kam.', 'provenance' => $mirecourt['nl']],
        ],
        'Violoncelle d\'orchestre « Grave »' => [
            'en' => ['name' => '“Grave” orchestral cello', 'description' => 'Higher-grade instrument with a dark, warm voice.', 'provenance' => $markneukirchen['en']],
            'es' => ['name' => 'Violonchelo de orquesta «Grave»', 'description' => 'Instrumento de gama superior, de voz oscura y cálida.', 'provenance' => $markneukirchen['es']],
            'nl' => ['name' => 'Orkestcello "Grave"', 'description' => 'Instrument van een hogere klasse met een donkere, warme stem.', 'provenance' => $markneukirchen['nl']],
        ],
        'Violoncelle de luthier Élise Hartmann' => [
            'en' => ['name' => 'Cello by luthier Élise Hartmann', 'description' => 'Handmade cello with an oil varnish and a great depth of tone.', 'provenance' => $mittenwald['en']],
            'es' => ['name' => 'Violonchelo de luthier Élise Hartmann', 'description' => 'Violonchelo hecho a mano, barniz al aceite, gran profundidad de timbre.', 'provenance' => $mittenwald['es']],
            'nl' => ['name' => 'Cello van vioolbouwster Élise Hartmann', 'description' => 'Handgemaakte cello met olievernis en een grote diepte van klank.', 'provenance' => $mittenwald['nl']],
        ],
        'Violoncelle ancien, école de Venise, vers 1760' => [
            'en' => ['name' => 'Antique cello, Venetian school, c. 1760', 'description' => 'A collector\'s piece of great rarity with a documented history, certificate and appraisal included.', 'provenance' => $venise['en']],
            'es' => ['name' => 'Violonchelo antiguo, escuela de Venecia, hacia 1760', 'description' => 'Pieza de colección de gran rareza, con historia documentada; certificado y peritaje incluidos.', 'provenance' => $venise['es']],
            'nl' => ['name' => 'Antieke cello, Venetiaanse school, omstreeks 1760', 'description' => 'Verzamelstuk van grote zeldzaamheid met een gedocumenteerde geschiedenis; certificaat en taxatierapport inbegrepen.', 'provenance' => $venise['nl']],
        ],

        // --- Archets de violoncelle ---
        'Archet de violoncelle en fibre de carbone' => [
            'en' => ['name' => 'Carbon fibre cello bow', 'description' => 'Solid bow offering excellent value for money.', 'provenance' => $partenaire['en']],
            'es' => ['name' => 'Arco de violonchelo de fibra de carbono', 'description' => 'Arco sólido con una excelente relación calidad-precio.', 'provenance' => $partenaire['es']],
            'nl' => ['name' => 'Cellostrijkstok van koolstofvezel', 'description' => 'Stevige strijkstok met een uitstekende prijs-kwaliteitverhouding.', 'provenance' => $partenaire['nl']],
        ],
        'Archet de violoncelle pernambouc' => [
            'en' => ['name' => 'Pernambuco cello bow', 'description' => 'Round pernambuco stick with an ebony frog.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Arco de violonchelo de pernambuco', 'description' => 'Caña redonda de pernambuco, talón de ébano.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Cellostrijkstok van pernambuco', 'description' => 'Ronde stok van pernambuco, met een ebbenhouten slof.', 'provenance' => $mirecourt['nl']],
        ],
        'Archet de violoncelle de maître' => [
            'en' => ['name' => 'Master cello bow', 'description' => 'Soloist\'s bow with a precise balance and a silver-mounted frog.', 'provenance' => $markneukirchen['en']],
            'es' => ['name' => 'Arco de violonchelo de maestro', 'description' => 'Arco de solista, equilibrio preciso, talón montado en plata.', 'provenance' => $markneukirchen['es']],
            'nl' => ['name' => 'Meesterstrijkstok voor cello', 'description' => 'Solistenstok met een nauwkeurige balans en zilverbeslag op de slof.', 'provenance' => $markneukirchen['nl']],
        ],
        'Archet de violoncelle, vers 1900' => [
            'en' => ['name' => 'Cello bow, c. 1900', 'description' => 'Antique French bow in top-quality pernambuco, with an expert\'s certificate.', 'provenance' => $paris['en']],
            'es' => ['name' => 'Arco de violonchelo, hacia 1900', 'description' => 'Arco francés antiguo, de pernambuco de gran calidad, con certificado de experto.', 'provenance' => $paris['es']],
            'nl' => ['name' => 'Cellostrijkstok, omstreeks 1900', 'description' => 'Antieke Franse strijkstok van pernambuco van topkwaliteit, met expertisecertificaat.', 'provenance' => $paris['nl']],
        ],

        // --- Cordes de violoncelle ---
        'Jeu de cordes de violoncelle, métal filé' => [
            'en' => ['name' => 'Cello string set, wound metal', 'description' => 'Complete A-D-G-C set with a powerful sound.'],
            'es' => ['name' => 'Juego de cuerdas de violonchelo, metal entorchado', 'description' => 'Juego completo la-re-sol-do, sonido potente.'],
            'nl' => ['name' => 'Set cellosnaren, omwonden metaal', 'description' => 'Complete set a-d-g-c met een krachtige klank.'],
        ],
        'Jeu de cordes de violoncelle synthétiques' => [
            'en' => ['name' => 'Synthetic cello string set', 'description' => 'Supple strings with a warm tone.'],
            'es' => ['name' => 'Juego de cuerdas de violonchelo sintéticas', 'description' => 'Cuerdas flexibles de timbre cálido.'],
            'nl' => ['name' => 'Set synthetische cellosnaren', 'description' => 'Soepele snaren met een warme klank.'],
        ],
        'Corde de do, tension moyenne' => [
            'en' => ['name' => 'C string, medium tension', 'description' => 'C string with a deep response.'],
            'es' => ['name' => 'Cuerda de do, tensión media', 'description' => 'Cuerda de do de respuesta profunda.'],
            'nl' => ['name' => 'C-snaar, gemiddelde spanning', 'description' => 'C-snaar met een diepe aanspraak.'],
        ],
        'Jeu de cordes de violoncelle, boyau' => [
            'en' => ['name' => 'Cello string set, gut', 'description' => 'Plain gut strings with a Baroque sound.'],
            'es' => ['name' => 'Juego de cuerdas de violonchelo, tripa', 'description' => 'Cuerdas de tripa desnuda, sonoridad barroca.'],
            'nl' => ['name' => 'Set cellosnaren, darm', 'description' => 'Blanke darmsnaren met een barokke klank.'],
        ],

        // --- Housses et étuis de violoncelle ---
        'Housse de violoncelle rembourrée' => [
            'en' => ['name' => 'Padded cello cover', 'description' => 'Padded 4/4 cover with pockets for bow and sheet music.'],
            'es' => ['name' => 'Funda de violonchelo acolchada', 'description' => 'Funda acolchada 4/4, con bolsillos para el arco y las partituras.'],
            'nl' => ['name' => 'Gevoerde cellohoes', 'description' => 'Gevoerde hoes 4/4 met zakken voor strijkstok en bladmuziek.'],
        ],
        'Étui rigide de violoncelle en composite' => [
            'en' => ['name' => 'Rigid composite cello case', 'description' => 'Lightweight, durable case with built-in wheels.'],
            'es' => ['name' => 'Estuche rígido de violonchelo de material compuesto', 'description' => 'Estuche ligero y resistente, con ruedas integradas.'],
            'nl' => ['name' => 'Harde cellokoffer van composiet', 'description' => 'Lichte en sterke koffer met ingebouwde wielen.'],
        ],
        'Housse de violoncelle 3/4' => [
            'en' => ['name' => '3/4 cello cover', 'description' => 'Student cover for young cellists.'],
            'es' => ['name' => 'Funda de violonchelo 3/4', 'description' => 'Funda de estudio para jóvenes violonchelistas.'],
            'nl' => ['name' => 'Cellohoes 3/4', 'description' => 'Studiehoes voor jonge cellisten.'],
        ],
        'Étui de violoncelle en bois' => [
            'en' => ['name' => 'Wooden cello case', 'description' => 'Luthier\'s case with a velvet lining and brass locks.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Estuche de violonchelo de madera', 'description' => 'Estuche de luthier, interior de terciopelo y cierres de latón.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Houten cellokoffer', 'description' => 'Koffer van vioolbouwerskwaliteit, met fluwelen voering en messing sloten.', 'provenance' => $mirecourt['nl']],
        ],

        // --- Accessoires de violoncelle ---
        'Pique de violoncelle en carbone' => [
            'en' => ['name' => 'Carbon cello endpin', 'description' => 'Adjustable endpin with a hardened steel tip.'],
            'es' => ['name' => 'Pica de violonchelo de carbono', 'description' => 'Pica regulable, punta de acero templado.'],
            'nl' => ['name' => 'Cellostekel van koolstofvezel', 'description' => 'Verstelbare stekel met een punt van gehard staal.'],
        ],
        'Support de pique antidérapant' => [
            'en' => ['name' => 'Non-slip endpin stop', 'description' => 'Non-slip rest suitable for all floors.'],
            'es' => ['name' => 'Tope de pica antideslizante', 'description' => 'Base antideslizante para todo tipo de suelos.'],
            'nl' => ['name' => 'Antislip stekelhouder', 'description' => 'Antislipplaatje geschikt voor alle vloeren.'],
        ],
        'Chevalet de violoncelle' => [
            'en' => ['name' => 'Cello bridge', 'description' => 'Hand-cut maple bridge.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Puente de violonchelo', 'description' => 'Puente de arce tallado a mano.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Cellokam', 'description' => 'Met de hand gesneden kam van esdoorn.', 'provenance' => $mirecourt['nl']],
        ],
        'Sourdine de violoncelle en caoutchouc' => [
            'en' => ['name' => 'Rubber cello mute', 'description' => 'Practice mute.'],
            'es' => ['name' => 'Sordina de violonchelo de caucho', 'description' => 'Sordina de estudio.'],
            'nl' => ['name' => 'Rubberen cellodemper', 'description' => 'Studiedemper.'],
        ],

        // --- Colophanes ---
        'Colophane claire pour violon' => [
            'en' => ['name' => 'Light rosin for violin', 'description' => 'Pure rosin with a smooth grip.'],
            'es' => ['name' => 'Colofonia clara para violín', 'description' => 'Colofonia pura de adherencia suave.'],
            'nl' => ['name' => 'Lichte hars voor viool', 'description' => 'Zuivere vioolhars met soepele grip.'],
        ],
        'Colophane sombre pour violoncelle' => [
            'en' => ['name' => 'Dark rosin for cello', 'description' => 'Soft rosin for the low strings.'],
            'es' => ['name' => 'Colofonia oscura para violonchelo', 'description' => 'Colofonia blanda para las cuerdas graves.'],
            'nl' => ['name' => 'Donkere hars voor cello', 'description' => 'Zachte hars voor de lage snaren.'],
        ],
        'Colophane de luxe en coffret bois' => [
            'en' => ['name' => 'Luxury rosin in a wooden box', 'description' => 'High-altitude resin in a maple box.', 'provenance' => $mirecourt['en']],
            'es' => ['name' => 'Colofonia de lujo en estuche de madera', 'description' => 'Resina de altura, en un estuche de arce.', 'provenance' => $mirecourt['es']],
            'nl' => ['name' => 'Luxe hars in houten doosje', 'description' => 'Hars uit de hoge bergen, in een doosje van esdoorn.', 'provenance' => $mirecourt['nl']],
        ],
        'Colophane hypoallergénique' => [
            'en' => ['name' => 'Hypoallergenic rosin', 'description' => 'Dust-free, for players with sensitivities.'],
            'es' => ['name' => 'Colofonia hipoalergénica', 'description' => 'Sin polvo, para músicos sensibles.'],
            'nl' => ['name' => 'Hypoallergene hars', 'description' => 'Stofvrij, voor muzikanten met een gevoelige huid of luchtwegen.'],
        ],

        // --- Entretien et nettoyage ---
        'Kit d\'entretien du vernis' => [
            'en' => ['name' => 'Varnish care kit', 'description' => 'Gentle cleaner and polish for varnished instruments.'],
            'es' => ['name' => 'Kit de mantenimiento del barniz', 'description' => 'Limpiador y abrillantador suaves para instrumentos barnizados.'],
            'nl' => ['name' => 'Onderhoudsset voor vernis', 'description' => 'Milde reiniger en polish voor gevernisde instrumenten.'],
        ],
        'Chiffon microfibre pour cordes et caisse' => [
            'en' => ['name' => 'Microfibre cloth for strings and body', 'description' => 'Set of two microfibre cloths.'],
            'es' => ['name' => 'Paño de microfibra para cuerdas y caja', 'description' => 'Lote de dos paños de microfibra.'],
            'nl' => ['name' => 'Microvezeldoek voor snaren en klankkast', 'description' => 'Set van twee microvezeldoeken.'],
        ],
        'Huile de maintien pour touche en ébène' => [
            'en' => ['name' => 'Conditioning oil for ebony fingerboards', 'description' => '30 ml bottle that protects the wood.'],
            'es' => ['name' => 'Aceite de mantenimiento para diapasón de ébano', 'description' => 'Frasco de 30 ml, protege la madera.'],
            'nl' => ['name' => 'Onderhoudsolie voor ebbenhouten toets', 'description' => 'Flesje van 30 ml, beschermt het hout.'],
        ],
        'Hygromètre et humidificateur d\'étui' => [
            'en' => ['name' => 'Case hygrometer and humidifier', 'description' => 'Keeps the humidity level stable.'],
            'es' => ['name' => 'Higrómetro y humidificador de estuche', 'description' => 'Mantiene estable el grado de humedad.'],
            'nl' => ['name' => 'Hygrometer en bevochtiger voor in de koffer', 'description' => 'Houdt de luchtvochtigheid stabiel.'],
        ],

        // --- Accordeurs et métronomes ---
        'Accordeur à pince chromatique' => [
            'en' => ['name' => 'Chromatic clip-on tuner', 'description' => 'Clip-on tuner with a backlit display.'],
            'es' => ['name' => 'Afinador de pinza cromático', 'description' => 'Afinador de pinza con pantalla retroiluminada.'],
            'nl' => ['name' => 'Chromatische klemstemmer', 'description' => 'Klemstemmer met verlicht scherm.'],
        ],
        'Métronome mécanique en bois' => [
            'en' => ['name' => 'Wooden mechanical metronome', 'description' => 'Pyramid-shaped metronome in a walnut finish.'],
            'es' => ['name' => 'Metrónomo mecánico de madera', 'description' => 'Metrónomo de pirámide, acabado en nogal.'],
            'nl' => ['name' => 'Mechanische metronoom van hout', 'description' => 'Piramidevormige metronoom met notenhouten afwerking.'],
        ],
        'Métronome numérique de poche' => [
            'en' => ['name' => 'Digital pocket metronome', 'description' => 'Compact, from 30 to 250 bpm.'],
            'es' => ['name' => 'Metrónomo digital de bolsillo', 'description' => 'Compacto, de 30 a 250 bpm.'],
            'nl' => ['name' => 'Digitale zakmetronoom', 'description' => 'Compact, van 30 tot 250 bpm.'],
        ],
        'Accordeur-métronome combiné' => [
            'en' => ['name' => 'Combined tuner-metronome', 'description' => 'Two functions in a single device.'],
            'es' => ['name' => 'Afinador-metrónomo combinado', 'description' => 'Dos funciones en un solo aparato.'],
            'nl' => ['name' => 'Gecombineerde stemmer-metronoom', 'description' => 'Twee functies in één apparaat.'],
        ],
    ],
];
