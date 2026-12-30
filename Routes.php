<?php
/**
 * Routes.php — BabiSoft Framework
 * API REST complète — tous modules
 */

header('Content-Type: application/json; charset=utf-8');

exigerAcces();   // aucune route métier sans employé connecté (App/Authentification.php)

//  CONNEXION

App::route('POST', '/connexion', function () {
    // Le type JSON empêche un formulaire d'un autre site d'ouvrir une session
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        ErrorCode(400, 'Requête JSON attendue');
    }
    $data = getSecureJsonInput();
    $email = is_array($data) && is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';
    $motDePasse = is_array($data) && is_string($data['mot_de_passe'] ?? null) ? $data['mot_de_passe'] : '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $motDePasse === '') {
        ErrorCode(400, 'E-mail et mot de passe obligatoires');
    }
    if (!Security::checkLoginAttempts($email)) {
        ErrorCode(429, 'Trop de tentatives. Réessayez plus tard.');
    }
    $user = employeActif($email);
    if ($user === null || !Security::verifyPassword($motDePasse, $user->Password->value)) {
        Security::recordLoginAttempt($email, false);
        ErrorCode(401, 'E-mail ou mot de passe incorrect');
    }
    Security::recordLoginAttempt($email, true);
    session_regenerate_id(true);
    $_SESSION['employe'] = $email;
    $_SESSION['derniere_activite'] = time();
    $_SESSION['jeton_csrf'] = bin2hex(random_bytes(32));
    reponseSession($user);
});

App::route('GET', '/session', function () {
    reponseSession(employeActif($_SESSION['employe']));
});

App::route('POST', '/deconnexion', function () {
    fermerSession();
    echo json_encode(['status' => 200]);
});

App::route('GET', '/', function () {
    header('location: public/bien.html');
});


//  OUTILS COMMUNS

define('TAUX_TVA', 18);   // TVA en pourcentage

// Transforme un enregistrement en tableau
function bienChamps($rec, array $noms) {
    $r = [];
    foreach ($noms as $n) {
        $v = $rec->$n->value;
        // MySQL renvoie 0000-00-00 pour une date vide
        $r[$n] = ($v === null || $v === '0000-00-00' || $v === '0000-00-00 00:00:00') ? '' : $v;
    }
    return $r;
}

// Protection contre les injetions SQL
function controleSaisie($donnees) {
    if (is_array($donnees)) {
        foreach ($donnees as $valeur) {
            controleSaisie($valeur);
        }
        return;
    }
    if (is_string($donnees) && preg_match('/["\\\\]/', $donnees)) {
        ErrorCode(400, 'Les caractères " et \ sont interdits dans les données');
    }
}

// Libellé automatique du total d'une catégorie selon sa nature et le nombre de catégories
function libelleTotalAuto($type, $nbSections) {
    $noms = ['MO' => 'main d’œuvre', 'FOURNITURE' => 'fourniture', 'AUTRE' => 'autres prestations'];
    return ($nbSections > 1 ? 'Sous total ' : 'Total ') . ($noms[$type] ?? $noms['MO']);
}

// Échéances issues des conditions de vente : un règlement par nature (fourniture, main d'œuvre, autres),
// en pourcentages de la part TTC de cette nature. Une nature sans prix n'a pas d'échéance.
function echeancesConditions($conditions, $totauxNature, $ttc) {
    $ordre = ['FOURNITURE', 'MO', 'AUTRE'];
    $noms = ['FOURNITURE' => 'des fournitures', 'MO' => 'de la main d\'œuvre', 'AUTRE' => 'des autres prestations'];
    if ($conditions === null) {
        $conditions = [];
    }
    if (!is_array($conditions)) {
        ErrorCode(400, 'Les conditions de règlement sont invalides');
    }
    $parNature = [];
    foreach ($conditions as $c) {
        if (!is_array($c) || !in_array($c['nature'] ?? '', $ordre, true)) {
            ErrorCode(400, 'Condition de règlement : nature invalide (FOURNITURE, MO ou AUTRE)');
        }
        if (!isset($totauxNature[$c['nature']])) {
            ErrorCode(400, 'Condition de règlement : cette nature ne figure pas dans le devis');
        }
        $parNature[$c['nature']] = $c['lignes'] ?? [];
    }
    $payantes = [];
    foreach ($ordre as $n) {
        if (($totauxNature[$n] ?? 0) > 0) {
            $payantes[] = $n;
        }
    }
    $sommeHt = 0;
    foreach ($payantes as $n) {
        $sommeHt += $totauxNature[$n];
    }
    $res = [];
    $no = 0;
    $cumulNature = 0;
    foreach ($payantes as $i => $nature) {
        $ttcNature = ($i === count($payantes) - 1) ? $ttc - $cumulNature : (int) round($ttc * $totauxNature[$nature] / $sommeHt);
        $cumulNature += $ttcNature;
        $lignes = $parNature[$nature] ?? [];
        if ($lignes === [] || $lignes === null) {
            $lignes = [['pourcentage' => 100, 'texte' => 'à la commande']];
        }
        if (!is_array($lignes) || count($lignes) > 10) {
            ErrorCode(400, 'Règlement ' . $noms[$nature] . ' : 10 lignes au plus');
        }
        $lignes = array_values($lignes);
        $somme = 0;
        foreach ($lignes as $l) {
            if (!is_array($l)) {
                ErrorCode(400, 'Règlement ' . $noms[$nature] . ' : ligne invalide');
            }
            $pct = $l['pourcentage'] ?? null;
            if (!is_numeric($pct) || (float) $pct <= 0 || (float) $pct !== (float) (int) $pct) {
                ErrorCode(400, 'Règlement ' . $noms[$nature] . ' : chaque pourcentage doit être un entier supérieur à 0');
            }
            $somme += (int) $pct;
        }
        if ($somme !== 100) {
            ErrorCode(400, 'Règlement ' . $noms[$nature] . " : la somme des pourcentages doit faire 100 (actuellement $somme)");
        }
        $cumul = 0;
        $nb = count($lignes);
        foreach ($lignes as $k => $l) {
            $pct = (int) $l['pourcentage'];
            $montant = ($k === $nb - 1) ? $ttcNature - $cumul : (int) round($ttcNature * $pct / 100);
            $cumul += $montant;
            $texte = texteCourt($l['texte'] ?? '', 100, 'Règlement ' . $noms[$nature] . ' : le texte');
            $res[] = [
                'no_echeance' => ++$no,
                'libelle'     => $texte !== '' ? $texte : 'Échéance ' . ($k + 1),
                'pourcentage' => $pct,
                'montant'     => $montant,
                'date_prevue' => '',
                'base_type'   => $nature,
            ];
        }
    }
    return $res;
}

// Texte facultatif court : renvoie la chaîne nettoyée ou refuse la saisie
function texteCourt($valeur, $max, $nom) {
    if ($valeur === null || $valeur === '') {
        return '';
    }
    if (!is_string($valeur) || preg_match('/[\x00-\x1F]/', $valeur)) {
        ErrorCode(400, "$nom contient des caractères non autorisés");
    }
    $valeur = trim($valeur);
    if (mb_strlen($valeur) > $max) {
        ErrorCode(400, "$nom ne doit pas dépasser $max caractères");
    }
    return $valeur;
}

// Un code : lettres, chiffres, tiret et souligné, 20 max
function codeValide($c) {
    return is_string($c) && preg_match('/^[A-Za-z0-9_-]{1,20}$/', $c) === 1;
}

// Une date au format AAAA-MM-JJ 
function dateValide($d) {
    if (!is_string($d)) {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

// Lit le JSON reçu et refuse les données absentes ou dangereuses
function lireDonnees() {
    $data = getSecureJsonInput();
    if (empty($data) || !is_array($data)) {
        ErrorCode(400, 'Données JSON manquantes ou invalides');
    }
    controleSaisie($data);
    return $data;
}

// App::Insert attend une LISTE d'objets
function enveloppeListe(array $data) {
    if (array_keys($data) !== range(0, count($data) - 1)) {
        $data = [$data];
    }
    foreach ($data as $element) {
        if (!is_array($element)) {
            ErrorCode(400, 'Format invalide : un objet ou une liste d\'objets est attendu');
        }
    }
    return $data;
}

// Prochain numéro d'un document : PREFIXE-ANNEE-001, 002
function prochainNumero($table, $prefixe) {
    $debut = $prefixe . '-' . date('Y') . '-';
    $max = 0;
    $tous = $table->FindSet();
    if ($tous) {
        foreach ($tous as $r) {
            $num = $r->numero->value;
            if (strpos($num, $debut) === 0) {
                $max = max($max, (int) substr($num, strlen($debut)));
            }
        }
    }
    return $debut . str_pad($max + 1, 3, '0', STR_PAD_LEFT);
}

function prochainNumeroFacture() {
    $debut = 'FAC-' . date('Y') . '-';
    $max = 0;
    $factures = new Facture();
    $rows = $factures->FindSet();
    if ($rows) {
        foreach ($rows as $facture) {
            $numero = (string) $facture->numero->value;
            if (strpos($numero, $debut) === 0) {
                $max = max($max, (int) substr($numero, strlen($debut)));
            }
        }
    }

    $lignes = new LigneFacture();
    $rows = $lignes->FindSet();
    if ($rows) {
        foreach ($rows as $ligne) {
            $numero = (string) $ligne->numero_facture->value;
            if (strpos($numero, $debut) === 0) {
                $max = max($max, (int) substr($numero, strlen($debut)));
            }
        }
    }
    return $debut . str_pad($max + 1, 3, '0', STR_PAD_LEFT);
}

function tauxTvaDocument($document) {
    $taux = $document->taux_tva->value;
    if ($taux === null || $taux === '') {
        return (int) $document->montant_tva->value > 0 ? TAUX_TVA : 0;
    }
    return (int) $taux;
}

function calculerTotauxDocument($sousTotalHt, $tauxTva, $remisePourcentage) {
    $montantRemise = (int) round($sousTotalHt * $remisePourcentage / 100);
    $totalHt = $sousTotalHt - $montantRemise;
    $montantTva = (int) round($totalHt * $tauxTva / 100);
    return [
        'total_ht' => $totalHt,
        'montant_tva' => $montantTva,
        'total_ttc' => $totalHt + $montantTva,
        'remise_pourcentage' => $remisePourcentage,
        'montant_remise' => $montantRemise,
        'taux_tva' => $tauxTva,
    ];
}

function prochainCodeClient() {
    $annee = date('y');
    $debut = 'CL-' . $annee . '-';
    $max = 0;
    $clients = new Client();
    $rows = $clients->FindSet();
    if ($rows) {
        foreach ($rows as $client) {
            if (preg_match('/^CL-' . $annee . '-(\d+)$/', (string) $client->code->value, $match)) {
                $max = max($max, (int) $match[1]);
            }
        }
    }
    return $debut . str_pad($max + 1, 3, '0', STR_PAD_LEFT);
}

function normaliserNomClient($nom) {
    $nom = preg_replace('/\s+/u', ' ', trim((string) $nom));
    return function_exists('mb_strtolower') ? mb_strtolower($nom, 'UTF-8') : strtolower($nom);
}

function normaliserTelephoneClient($telephone) {
    return preg_replace('/\D+/', '', (string) $telephone);
}

function clientExistantParIdentite(array $data) {
    $nom = normaliserNomClient($data['Nom'] ?? '');
    $telephone = normaliserTelephoneClient($data['telephone'] ?? '');
    if ($nom === '' || $telephone === '') {
        return null;
    }

    $clients = new Client();
    $rows = $clients->FindSet();
    if ($rows) {
        foreach ($rows as $client) {
            if (normaliserNomClient($client->Nom->value) === $nom
                && normaliserTelephoneClient($client->telephone->value) === $telephone) {
                return (string) $client->code->value;
            }
        }
    }
    return null;
}

function validerDonneesClient(array $data) {
    $nom = $data['Nom'] ?? '';
    if (!is_string($nom) || trim($nom) === '') {
        ErrorCode(400, 'Le nom du client ou de l’entreprise est obligatoire');
    }
    if (mb_strlen($nom) > 100) {
        ErrorCode(400, 'Le nom du client ou de l’entreprise ne peut pas dépasser 100 caractères');
    }
    $validees = ['Nom' => trim($nom)];
    foreach (['telephone' => 30, 'email' => 100, 'adresse' => 150] as $field => $limit) {
        $value = $data[$field] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit) {
            ErrorCode(400, "Le champ $field est invalide ou trop long");
        }
        $validees[$field] = trim($value);
    }
    return $validees;
}

function enregistrerClient(array $data, $code = null) {
    $data = validerDonneesClient($data);
    if ($code === null) {
        $codeExistant = clientExistantParIdentite($data);
        if ($codeExistant !== null) {
            return $codeExistant;
        }
        $code = prochainCodeClient();
    }
    if (!codeValide($code)) {
        ErrorCode(400, 'Code client invalide');
    }
    $existing = new Client();
    if ($existing->get($code)) {
        ErrorCode(409, "Le client '$code' existe déjà");
    }

    $client = new Client();
    $client->Validate('code', $code);
    $client->Validate('Nom', $data['Nom']);
    foreach (['telephone', 'email', 'adresse'] as $field) {
        $value = $data[$field];
        if ($value !== '') {
            $client->Validate($field, $value);
        }
    }
    $client->Insert();
    return $code;
}

// Statut affiché d'une facture : une facture impayée dont ladate d'echeance est dépassée est « En retard »
function statutAffiche($statut, $dateEcheance) {
    if ($statut === 'Impayée' && dateValide($dateEcheance) && $dateEcheance < date('Y-m-d')) {
        return 'En retard';
    }
    return $statut;
}

//  CLIENTS

App::route('GET', '/clients', function () {
    $client = new Client();
    if ($client->FindSet()) {
        echo $client;
    } else {
        echo '[]';
    }
});

App::route('POST', '/clients', function () {
    $data = enveloppeListe(lireDonnees());
    $codes = [];
    foreach ($data as $clientData) {
        $codes[] = enregistrerClient($clientData);
    }
    db->commit();   // valide la transaction ouverte au début de la requête
    http_response_code(201);
    echo json_encode(['status' => 201, 'codes' => $codes], JSON_UNESCAPED_UNICODE);
});

//  PRODUITS

App::route('GET', '/produits', function () {
    $produit = new Produit();
    if ($produit->FindSet()) {
        echo $produit;
    } else {
        echo '[]';
    }
});

App::route('POST', '/produits', function () {
    $data = enveloppeListe(lireDonnees());
    App::Insert(Produit::class, $data);
    db->commit();
});

//  DEVIS

// ── Liste des devis
App::route('GET', '/devis', function () {
    $d = new Devis();
    $liste = [];
    $rows = $d->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $ligne = bienChamps($r, ['numero', 'date_devis', 'code_client',
                'statut', 'mode_paiement', 'total_ht', 'montant_tva', 'total_ttc',
                'taux_tva', 'remise_pourcentage', 'montant_remise']);
            $ligne['taux_tva'] = tauxTvaDocument($r);
            $liste[] = $ligne;
        }
    }
    echo json_encode($liste, JSON_UNESCAPED_UNICODE);
});

// ── Un devis avec ses lignes et ses échéances 
App::route('GET', '/devis/{numero}', function ($numero) {
    $numero = urldecode($numero);
    if (!preg_match('/^DEV-\d{4}-\d{3,}$/', $numero)) {
        ErrorCode(400, 'Numéro de devis invalide');
    }
    $devis = new Devis();
    if (!$devis->get($numero)) {
        ErrorCode(404, "Devis '$numero' introuvable");
    }
    $res = bienChamps($devis, ['numero', 'date_devis', 'date_validite', 'code_client',
        'statut', 'mode_paiement', 'total_ht', 'montant_tva', 'total_ttc', 'taux_tva',
        'remise_pourcentage', 'montant_remise']);
    $res['taux_tva'] = tauxTvaDocument($devis);
    $res['objet'] = champOptionnel($devis, 'objet');
    $res['recap_detail'] = (int) $devis->recap_detail->value;
    $res['delai_realisation'] = champOptionnel($devis, 'delai_realisation');

    $res['lignes'] = [];
    $l = new LigneDevis();
    $l->setRange('numero_devis', $numero);
    $rows = $l->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res['lignes'][] = bienChamps($r, ['no_ligne', 'code_produit', 'categorie', 'designation',
                'quantite', 'prix_unitaire', 'total_ligne', 'section_no', 'section_type', 'section_titre', 'section_libelle',
                'section_note', 'section_continue', 'bloc_no', 'unite', 'type_ligne']);
        }
    }

    $res['echeances'] = [];
    $e = new EcheanceDevis();
    $e->setRange('numero_devis', $numero);
    $rows = $e->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res['echeances'][] = bienChamps($r, ['no_echeance', 'libelle',
                'pourcentage', 'montant', 'date_prevue', 'statut', 'base_type']);
        }
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
});

// ── Créer un devis
App::route('POST', '/devis', function () {
    $data = lireDonnees();

    //  Contrôles de base
    $codeClient = $data['code_client'] ?? '';
    $nouveauClient = $data['client'] ?? null;
    $lignes     = $data['lignes'] ?? [];
    $mode       = $data['mode_paiement'] ?? 'TOTALITE';
    if (isset($data['conditions'])) {
        $mode = 'CONDITIONS';   // conditions de vente : règlement par nature
    }
    $delai = texteCourt($data['delai_realisation'] ?? '', 100, 'Le délai de réalisation');
    $objet      = $data['objet'] ?? '';   // facultatif
    if (!is_string($objet) || mb_strlen(trim($objet)) > 150 || preg_match('/[\x00-\x1F]/', $objet)) {
        ErrorCode(400, 'L\'objet du devis ne peut pas dépasser 150 caractères');
    }
    $objet = trim($objet);
    $clientReutilise = false;

    if ($nouveauClient !== null) {
        if (!is_array($nouveauClient) || $codeClient !== '') {
            ErrorCode(400, 'Les informations d’un nouveau client doivent être fournies sans code_client');
        }
        $nouveauClient = validerDonneesClient($nouveauClient);
        $clientDejaEnregistre = clientExistantParIdentite($nouveauClient);
        if ($clientDejaEnregistre !== null) {
            $codeClient = $clientDejaEnregistre;
            $nouveauClient = null;
            $clientReutilise = true;
        } else {
            $codeClient = prochainCodeClient();
        }
    }
    if (!codeValide($codeClient)) {
        ErrorCode(400, 'Choisissez un client existant ou fournissez les informations du nouveau client');
    }
    if (!is_array($lignes) || count($lignes) === 0) {
        ErrorCode(400, 'Un devis doit avoir au moins une ligne');
    }
    if (!in_array($mode, ['TOTALITE', 'AVANCE', 'ETAPES', 'CONDITIONS'], true)) {
        ErrorCode(400, 'mode_paiement doit être TOTALITE, AVANCE ou ETAPES');
    }
    $dateValidite = $data['date_validite'] ?? date('Y-m-d', strtotime('+30 days'));
    if (!dateValide($dateValidite) || $dateValidite < date('Y-m-d')) {
        ErrorCode(400, 'date_validite invalide (format AAAA-MM-JJ, date non passée)');
    }

    if ($nouveauClient === null) {
        $client = new Client();
        if (!$client->get($codeClient)) {
            ErrorCode(404, "Client '$codeClient' introuvable");
        }
    }

    //  Calcul des lignes et des totaux
    //  Structure : catégories (titre facultatif) > désignations > prestations.
    //  Une ligne peut être une prestation (prix facultatif), un sous-titre, ou le montant « pour l'ensemble » (ens)
    //  d'une désignation, qui couvre les prestations sans prix.
    $lignesCalculees = [];
    $sousTotalHt = 0;
    $i = 0;
    $sections = [];
    $blocsVus = [];
    $numerosSections = [];
    $totauxNature = [];
    foreach ($lignes as $l) {
        $numerosSections[(int) (is_array($l) ? ($l['section_no'] ?? 1) : 1)] = true;
    }
    $nbSections = count($numerosSections);
    foreach ($lignes as $l) {
        $i++;
        if (!is_array($l)) {
            ErrorCode(400, "Ligne $i invalide");
        }
        $type = $l['type_ligne'] ?? 'LIGNE';
        if (!in_array($type, ['LIGNE', 'TITRE', 'ENS'], true)) {
            ErrorCode(400, "Ligne $i : type de ligne invalide");
        }
        $sectionNo = (int) ($l['section_no'] ?? 1);
        if ($sectionNo < 1 || $sectionNo > 50) {
            ErrorCode(400, "Ligne $i : numéro de catégorie invalide");
        }
        if (!isset($sections[$sectionNo])) {   // les valeurs de la catégorie sont celles de sa première ligne
            $libelle = texteCourt($l['section_libelle'] ?? '', 60, "Ligne $i : le libellé du total");
            $typeSection = $l['section_type'] ?? 'MO';
            if ($typeSection === '') {
                $typeSection = 'MO';
            }
            if (!in_array($typeSection, ['MO', 'FOURNITURE', 'AUTRE'], true)) {
                ErrorCode(400, "Ligne $i : nature de catégorie invalide (MO, FOURNITURE ou AUTRE)");
            }
            $sections[$sectionNo] = [
                'type'     => $typeSection,
                'titre'    => texteCourt($l['section_titre'] ?? '', 100, "Ligne $i : le titre de la catégorie"),
                'libelle'  => $libelle !== '' ? $libelle : libelleTotalAuto($typeSection, $nbSections),
                'note'     => texteCourt($l['section_note'] ?? '', 250, "Ligne $i : la note de la catégorie"),
                'continue' => empty($l['section_continue']) ? 0 : 1,
            ];
        }
        $categorie = texteCourt($l['categorie'] ?? '', 100, "Ligne $i : le titre de la désignation");
        if (isset($l['bloc_no']) && (int) $l['bloc_no'] > 0) {
            $blocNo = (int) $l['bloc_no'];
            if ($blocNo > 500) {
                ErrorCode(400, "Ligne $i : numéro de désignation invalide");
            }
        } else {   // ancien format : une désignation par titre
            $cle = $sectionNo . '|' . $categorie;
            if (!isset($blocsVus[$cle])) {
                $blocsVus[$cle] = count($blocsVus) + 1;
            }
            $blocNo = $blocsVus[$cle];
        }
        $unite = texteCourt($l['unite'] ?? '', 10, "Ligne $i : l'unité");
        $codeProduit = '';
        $quantite = 0;
        $prix = 0;

        if ($type === 'TITRE') {
            $designation = texteCourt($l['designation'] ?? '', 150, "Ligne $i : le sous-titre");
            if ($designation === '') {
                ErrorCode(400, "Ligne $i : le sous-titre est vide");
            }
            $unite = '';
        } elseif ($type === 'ENS') {
            $prixSaisi = $l['prix_unitaire'] ?? null;
            if (!is_numeric($prixSaisi) || (float) $prixSaisi <= 0 || (float) $prixSaisi !== (float) (int) $prixSaisi) {
                ErrorCode(400, "Ligne $i : le montant pour l'ensemble doit être un entier supérieur à 0");
            }
            $designation = 'Ensemble';
            $quantite = 1;
            $prix = (int) $prixSaisi;
            $unite = 'ens';
        } else {
            $codeProduit = $l['code_produit'] ?? '';
            if ($codeProduit !== '') {
                if (!is_numeric($l['quantite'] ?? null) || (float) $l['quantite'] <= 0) {
                    ErrorCode(400, "Ligne $i : la quantité doit être un nombre supérieur à 0");
                }
                if (!codeValide($codeProduit)) {
                    ErrorCode(400, "Ligne $i : code_produit invalide");
                }
                $produit = new Produit();
                if (!$produit->get($codeProduit)) {
                    ErrorCode(404, "Ligne $i : produit '$codeProduit' introuvable");
                }
                $designation = (string) $produit->designation->value;
                $prix = (int) $produit->prix_unitaire->value;
                $quantite = (float) $l['quantite'];
            } else {
                $designation = $l['designation'] ?? '';
                if (!is_string($designation) || trim($designation) === '' || mb_strlen($designation) > 150) {
                    ErrorCode(400, "Ligne $i : la désignation est obligatoire (150 caractères au plus)");
                }
                $designation = trim($designation);
                $prixSaisi = $l['prix_unitaire'] ?? null;
                $quantiteSaisie = $l['quantite'] ?? null;
                if ($prixSaisi === null || $prixSaisi === '') {   // prestation sans prix : comptée dans le montant « pour l'ensemble »
                    $quantite = (is_numeric($quantiteSaisie) && (float) $quantiteSaisie > 0) ? (float) $quantiteSaisie : 0;
                } else {
                    if (!is_numeric($prixSaisi) || (float) $prixSaisi <= 0 || (float) $prixSaisi !== (float) (int) $prixSaisi) {
                        ErrorCode(400, "Ligne $i : le prix unitaire doit être un entier supérieur à 0 (ou laissé vide)");
                    }
                    if (!is_numeric($quantiteSaisie) || (float) $quantiteSaisie <= 0) {
                        ErrorCode(400, "Ligne $i : la quantité doit être un nombre supérieur à 0");
                    }
                    $quantite = (float) $quantiteSaisie;
                    $prix = (int) $prixSaisi;
                }
            }
        }
        $totalLigne = (int) round($quantite * $prix);
        $sousTotalHt += $totalLigne;
        $totauxNature[$sections[$sectionNo]['type']] = ($totauxNature[$sections[$sectionNo]['type']] ?? 0) + $totalLigne;

        $lignesCalculees[] = [
            'no_ligne'        => $i,
            'code_produit'    => $codeProduit,
            'categorie'       => $categorie,
            'designation'     => $designation,
            'quantite'        => $quantite,
            'prix_unitaire'   => $prix,
            'total_ligne'     => $totalLigne,
            'section_no'      => $sectionNo,
            'section_type'    => $sections[$sectionNo]['type'],
            'section_titre'   => $sections[$sectionNo]['titre'],
            'section_libelle' => $sections[$sectionNo]['libelle'],
            'section_note'    => $sections[$sectionNo]['note'],
            'section_continue' => $sections[$sectionNo]['continue'],
            'bloc_no'         => $blocNo,
            'unite'           => $unite,
            'type_ligne'      => $type,
        ];
    }
    if ($sousTotalHt <= 0) {
        ErrorCode(400, "Saisissez au moins un prix : celui d'une prestation ou un montant pour l'ensemble d'une désignation");
    }
    $recapDetail = empty($data['recap_detail']) ? 0 : 1;
    $tauxTva = $data['taux_tva'] ?? TAUX_TVA;
    if (!is_numeric($tauxTva) || (float) $tauxTva !== (float) (int) $tauxTva
        || !in_array((int) $tauxTva, [0, TAUX_TVA], true)) {
        ErrorCode(400, 'taux_tva doit être 0 ou ' . TAUX_TVA);
    }
    $remisePourcentage = $data['remise_pourcentage'] ?? 0;
    if (!is_numeric($remisePourcentage) || (float) $remisePourcentage !== (float) (int) $remisePourcentage
        || (int) $remisePourcentage < 0 || (int) $remisePourcentage > 100) {
        ErrorCode(400, 'remise_pourcentage doit être un entier compris entre 0 et 100');
    }
    $totaux = calculerTotauxDocument($sousTotalHt, (int) $tauxTva, (int) $remisePourcentage);
    $totalHt = $totaux['total_ht'];
    $tva = $totaux['montant_tva'];
    $ttc = $totaux['total_ttc'];

    //  Échéances de paiement
    if ($mode === 'CONDITIONS') {
        $echeancesCalculees = echeancesConditions($data['conditions'], $totauxNature, $ttc);
    } else {
    if ($mode === 'TOTALITE') {
        $echeancesSaisies = [['libelle' => 'Paiement total avant les travaux', 'pourcentage' => 100]];
    } else {
        $echeancesSaisies = $data['echeances'] ?? [];
        if (!is_array($echeancesSaisies) || count($echeancesSaisies) < 2) {
            ErrorCode(400, 'Ce mode de paiement demande au moins 2 échéances');
        }
        $echeancesSaisies = array_values($echeancesSaisies);   // clés 0, 1, 2…
    }
    $somme = 0;
    foreach ($echeancesSaisies as $e) {
        if (!is_array($e)) {
            ErrorCode(400, 'Une échéance est invalide');
        }
        $pct = (int) ($e['pourcentage'] ?? 0);
        if ($pct <= 0) {
            ErrorCode(400, 'Chaque échéance doit avoir un pourcentage supérieur à 0');
        }
        $somme += $pct;
    }
    if ($somme !== 100) {
        ErrorCode(400, "La somme des pourcentages doit faire 100 (actuellement $somme)");
    }

    $echeancesCalculees = [];
    $cumul = 0;
    $nb = count($echeancesSaisies);
    foreach ($echeancesSaisies as $k => $e) {
        $pct = (int) $e['pourcentage'];
        // La dernière échéance prend le reste : la somme tombe toujours juste
        $montant = ($k === $nb - 1) ? $ttc - $cumul : (int) round($ttc * $pct / 100);
        $cumul += $montant;

        $datePrevue = $e['date_prevue'] ?? '';
        if ($datePrevue !== '' && !dateValide($datePrevue)) {
            ErrorCode(400, 'date_prevue invalide (format AAAA-MM-JJ)');
        }
        $echeancesCalculees[] = [
            'no_echeance' => $k + 1,
            'libelle'     => mb_substr((string) ($e['libelle'] ?? 'Échéance ' . ($k + 1)), 0, 100),
            'pourcentage' => $pct,
            'montant'     => $montant,
            'date_prevue' => $datePrevue,
        ];
    }
    }

    //  Numéro du devis : DEV-ANNEE-001, 002
    $numero = prochainNumero(new Devis(), 'DEV');

    // 5. Enregistrement (tout ou rien)
    try {
        if ($nouveauClient !== null) {
            enregistrerClient($nouveauClient, $codeClient);
        }
        $devis = new Devis();
        $devis->Validate('numero',        $numero);
        $devis->Validate('date_devis',    date('Y-m-d'));
        $devis->Validate('date_validite', $dateValidite);
        $devis->Validate('code_client',   $codeClient);
        $devis->Validate('statut',        'Ouvert');
        $devis->Validate('mode_paiement', $mode);
        $devis->Validate('objet',         $objet);
        $devis->Validate('recap_detail',  (string) $recapDetail);
        $devis->Validate('delai_realisation', $delai);
        $devis->Validate('total_ht',      (string) $totalHt);
        $devis->Validate('montant_tva',   (string) $tva);
        $devis->Validate('total_ttc',     (string) $ttc);
        $devis->Validate('taux_tva',      (string) $totaux['taux_tva']);
        $devis->Validate('remise_pourcentage', (string) $totaux['remise_pourcentage']);
        $devis->Validate('montant_remise', (string) $totaux['montant_remise']);
        $devis->Insert();

        foreach ($lignesCalculees as $lc) {
            $ligne = new LigneDevis();
            $ligne->Validate('numero_devis',  $numero);
            $ligne->Validate('no_ligne',      (string) $lc['no_ligne']);
            $ligne->Validate('code_produit',  $lc['code_produit']);
            $ligne->Validate('categorie',     $lc['categorie']);
            $ligne->Validate('designation',   $lc['designation']);
            $ligne->Validate('quantite',      (string) $lc['quantite']);
            $ligne->Validate('prix_unitaire', (string) $lc['prix_unitaire']);
            $ligne->Validate('total_ligne',   (string) $lc['total_ligne']);
            foreach (['section_no', 'section_type', 'section_titre', 'section_libelle', 'section_note', 'section_continue', 'bloc_no', 'unite', 'type_ligne'] as $champ) {
                $ligne->Validate($champ, (string) $lc[$champ]);
            }
            $ligne->Insert();
        }

        foreach ($echeancesCalculees as $ec) {
            $ech = new EcheanceDevis();
            $ech->Validate('numero_devis', $numero);
            $ech->Validate('no_echeance',  (string) $ec['no_echeance']);
            $ech->Validate('libelle',      $ec['libelle']);
            $ech->Validate('pourcentage',  (string) $ec['pourcentage']);
            $ech->Validate('montant',      (string) $ec['montant']);
            if ($ec['date_prevue'] !== '') {
                $ech->Validate('date_prevue', $ec['date_prevue']);
            }
            $ech->Validate('base_type', $ec['base_type'] ?? '');
            $ech->Validate('statut', 'À payer');
            $ech->Insert();
        }

        db->commit();   // passage à la caisse
    } catch (Throwable $ex) {
        db->rollback();
        ErrorCode(500, 'Erreur lors de l\'enregistrement du devis');
    }

    http_response_code(201);
    echo json_encode([
        'status'    => 201,
        'numero'    => $numero,
        'code_client' => $codeClient,
        'client_reutilise' => $clientReutilise,
        'total_ht'  => $totalHt,
        'tva'       => $tva,
        'total_ttc' => $ttc,
        'taux_tva' => $totaux['taux_tva'],
        'remise_pourcentage' => $totaux['remise_pourcentage'],
        'montant_remise' => $totaux['montant_remise'],
        'lignes'    => $lignesCalculees,
        'echeances' => $echeancesCalculees,
    ], JSON_UNESCAPED_UNICODE);
});

// ── Changer le statut d'un devis

App::route('POST', '/devis/{numero}/statut', function ($numero) {
    $numero = urldecode($numero);
    if (!preg_match('/^DEV-\d{4}-\d{3,}$/', $numero)) {
        ErrorCode(400, 'Numéro de devis invalide');
    }
    $data = lireDonnees();
    $nouveau = $data['statut'] ?? '';

    $devis = new Devis();
    if (!$devis->get($numero)) {
        ErrorCode(404, "Devis '$numero' introuvable");
    }
    $actuel = $devis->statut->value;

    $transitions = [
        'Ouvert' => ['Validé'],
        'Validé' => ['Accepté', 'Refusé'],
    ];
    if (!in_array($nouveau, $transitions[$actuel] ?? [], true)) {
        ErrorCode(409, "Le passage du statut « $actuel » à « $nouveau » est impossible");
    }

    $devis->Validate('statut', $nouveau);
    $devis->Modify();
    db->commit();

    echo json_encode(['status' => 200, 'numero' => $numero,
        'ancien_statut' => $actuel, 'statut' => $nouveau], JSON_UNESCAPED_UNICODE);
});

//  FACTURES

// ── Liste des factures
App::route('GET', '/factures', function () {
    $f = new Facture();
    $liste = [];
    $rows = $f->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $ligne = bienChamps($r, ['numero', 'date_facture', 'date_echeance', 'code_client',
                'numero_devis', 'statut', 'total_ht', 'montant_tva', 'total_ttc',
                'taux_tva', 'remise_pourcentage', 'montant_remise']);
            $ligne['taux_tva'] = tauxTvaDocument($r);
            $ligne['statut'] = statutAffiche($ligne['statut'], $ligne['date_echeance']);
            $liste[] = $ligne;
        }
    }
    echo json_encode($liste, JSON_UNESCAPED_UNICODE);
});

// ── Une facture avec ses lignes et son échéancier
App::route('GET', '/factures/{numero}', function ($numero) {
    $numero = urldecode($numero);
    if (!preg_match('/^FAC-\d{4}-\d{3,}$/', $numero)) {
        ErrorCode(400, 'Numéro de facture invalide');
    }
    $facture = new Facture();
    if (!$facture->get($numero)) {
        ErrorCode(404, "Facture '$numero' introuvable");
    }
    $res = bienChamps($facture, ['numero', 'date_facture', 'date_echeance', 'code_client',
        'numero_devis', 'statut', 'total_ht', 'montant_tva', 'total_ttc', 'taux_tva',
        'remise_pourcentage', 'montant_remise']);
    $res['taux_tva'] = tauxTvaDocument($facture);
    $res['statut'] = statutAffiche($res['statut'], $res['date_echeance']);
    $res['recap_detail'] = (int) $facture->recap_detail->value;

    $res['lignes'] = [];
    $l = new LigneFacture();
    $l->setRange('numero_facture', $numero);
    $rows = $l->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res['lignes'][] = bienChamps($r, ['no_ligne', 'code_produit', 'categorie', 'designation',
                'quantite', 'prix_unitaire', 'total_ligne', 'section_no', 'section_type', 'section_titre', 'section_libelle',
                'section_note', 'section_continue', 'bloc_no', 'unite', 'type_ligne']);
        }
    }

    $res['echeances'] = [];
    $reste = 0;
    if ($res['numero_devis'] !== '') {
        $e = new EcheanceDevis();
        $e->setRange('numero_devis', $res['numero_devis']);
        $rows = $e->FindSet();
        if ($rows) {
            foreach ($rows as $r) {
                $ech = bienChamps($r, ['no_echeance', 'libelle', 'pourcentage',
                    'montant', 'date_prevue', 'statut', 'base_type']);
                if ($ech['statut'] !== 'Payée') {
                    $reste += (int) $ech['montant'];
                }
                $res['echeances'][] = $ech;
            }
        }
    }
    $res['reste_a_payer'] = $reste;

    $res['paiements'] = [];
    $p = new Paiement();
    $p->setRange('numero_facture', $numero);
    $rows = $p->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res['paiements'][] = bienChamps($r, ['no_echeance', 'date_paiement', 'montant',
                'moyen', 'reference', 'saisi_par']);
        }
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
});

// ── Créer une facture à partir d'un devis accepté
App::route('POST', '/devis/{numero}/facture', function ($numero) {
    $numero = urldecode($numero);
    if (!preg_match('/^DEV-\d{4}-\d{3,}$/', $numero)) {
        ErrorCode(400, 'Numéro de devis invalide');
    }

    $data = getSecureJsonInput() ?? [];
    if (!is_array($data)) {
        ErrorCode(400, 'Données JSON invalides');
    }
    controleSaisie($data);

    $devis = new Devis();
    if (!$devis->get($numero)) {
        ErrorCode(404, "Devis '$numero' introuvable");
    }
    if ($devis->statut->value !== 'Accepté') {
        ErrorCode(409, 'Seul un devis au statut Accepté peut être facturé (statut actuel : '
            . $devis->statut->value . ')');
    }

    // Un devis ne donne qu'une seule facture
    $deja = new Facture();
    $deja->setRange('numero_devis', $numero);
    if ($deja->FindSet()) {
        ErrorCode(409, "Le devis '$numero' a déjà été facturé");
    }

    $dateEcheance = $data['date_echeance'] ?? date('Y-m-d', strtotime('+30 days'));
    if (!dateValide($dateEcheance) || $dateEcheance < date('Y-m-d')) {
        ErrorCode(400, 'date_echeance invalide (format AAAA-MM-JJ, date non passée)');
    }

    // Lignes du devis à copier
    $source = new LigneDevis();
    $source->setRange('numero_devis', $numero);
    $lignes = $source->FindSet();
    if (!$lignes) {
        ErrorCode(409, 'Le devis ne contient aucune ligne');
    }

    $numeroFacture = prochainNumeroFacture();

    try {
        $facture = new Facture();
        $facture->Validate('numero',        $numeroFacture);
        $facture->Validate('date_facture',  date('Y-m-d'));
        $facture->Validate('date_echeance', $dateEcheance);
        $facture->Validate('code_client',   $devis->code_client->value);
        $facture->Validate('numero_devis',  $numero);
        $facture->Validate('statut',        'Impayée');
        $facture->Validate('total_ht',      (string) $devis->total_ht->value);
        $facture->Validate('montant_tva',   (string) $devis->montant_tva->value);
        $facture->Validate('total_ttc',     (string) $devis->total_ttc->value);
        $facture->Validate('taux_tva',      (string) tauxTvaDocument($devis));
        $facture->Validate('remise_pourcentage', (string) ((int) $devis->remise_pourcentage->value));
        $facture->Validate('montant_remise', (string) ((int) $devis->montant_remise->value));
        $facture->Validate('recap_detail',  (string) ((int) $devis->recap_detail->value));
        $facture->Insert();

        $noLigne = 0;
        foreach ($lignes as $src) {
            $noLigne++;
            $ligne = new LigneFacture();
            $ligne->Validate('numero_facture', $numeroFacture);
            $ligne->Validate('no_ligne',       (string) $noLigne);
            $ligne->Validate('code_produit',   $src->code_produit->value);
            $ligne->Validate('categorie',      (string) $src->categorie->value);
            $ligne->Validate('designation',    $src->designation->value);
            $ligne->Validate('quantite',       (string) $src->quantite->value);
            $ligne->Validate('prix_unitaire',  (string) $src->prix_unitaire->value);
            $ligne->Validate('total_ligne',    (string) $src->total_ligne->value);
            foreach (['section_no', 'section_type', 'section_titre', 'section_libelle', 'section_note', 'section_continue', 'bloc_no', 'unite', 'type_ligne'] as $champ) {
                $ligne->Validate($champ, (string) $src->$champ->value);
            }
            $ligne->Insert();
        }

        db->commit();
    } catch (Throwable $ex) {
        db->rollback();
        // Deux demandes simultanées : la base refuse la seconde facture
        if (strpos($ex->getMessage(), 'uk_facture_devis') !== false) {
            ErrorCode(409, "Le devis '$numero' a déjà été facturé");
        }
        ErrorCode(500, 'Erreur lors de l\'enregistrement de la facture');
    }

    http_response_code(201);
    echo json_encode([
        'status'        => 201,
        'numero'        => $numeroFacture,
        'numero_devis'  => $numero,
        'date_echeance' => $dateEcheance,
        'total_ht'      => (int) $devis->total_ht->value,
        'tva'           => (int) $devis->montant_tva->value,
        'total_ttc'     => (int) $devis->total_ttc->value,
        'taux_tva'      => tauxTvaDocument($devis),
        'remise_pourcentage' => (int) $devis->remise_pourcentage->value,
        'montant_remise' => (int) $devis->montant_remise->value,
        'nb_lignes'     => count($lignes),
    ], JSON_UNESCAPED_UNICODE);
});

// ── Enregistrer le paiement d'une échéance 
// Quand toutes les échéances sont payées, la facture passe à « Payée »
App::route('POST', '/factures/{numero}/paiement', function ($numero) {
    $numero = urldecode($numero);
    if (!preg_match('/^FAC-\d{4}-\d{3,}$/', $numero)) {
        ErrorCode(400, 'Numéro de facture invalide');
    }
    $data = lireDonnees();
    $no = $data['no_echeance'] ?? null;
    if (!is_numeric($no) || (int) $no < 1) {
        ErrorCode(400, 'no_echeance obligatoire (nombre entier supérieur à 0)');
    }
    $no = (string) (int) $no;

    $moyen = $data['moyen'] ?? '';
    if (!in_array($moyen, ['Espèces', 'Virement', 'Chèque', 'Mobile Money'], true)) {
        ErrorCode(400, 'Moyen de paiement obligatoire : Espèces, Virement, Chèque ou Mobile Money');
    }
    $datePaiement = $data['date_paiement'] ?? date('Y-m-d');
    $d = is_string($datePaiement) ? DateTime::createFromFormat('!Y-m-d', $datePaiement) : false;
    if (!$d || $d->format('Y-m-d') !== $datePaiement || $datePaiement > date('Y-m-d')) {
        ErrorCode(400, 'Date de paiement invalide ou dans le futur');
    }
    $reference = $data['reference'] ?? '';   // facultative
    if (!is_string($reference) || mb_strlen(trim($reference)) > 60 || preg_match('/[\x00-\x1F"\\\\]/', $reference)) {
        ErrorCode(400, 'Référence invalide (60 caractères maximum, sans guillemets)');
    }
    $reference = trim($reference);

    // Verrou : deux paiements sur la même facture passent l'un après l'autre
    // (le format du numéro est contrôlé plus haut)
    $tenantSql = db->getConnect()->quote(Table::getTenantCode());
    db->getResult("SELECT numero FROM facture WHERE numero = '$numero' AND Tenant_code = $tenantSql FOR UPDATE");

    $facture = new Facture();
    if (!$facture->get($numero)) {
        ErrorCode(404, "Facture '$numero' introuvable");
    }
    if ($facture->statut->value === 'Payée') {
        ErrorCode(409, 'Cette facture est déjà payée');
    }
    $numeroDevis = $facture->numero_devis->value;
    if ($numeroDevis === '') {
        ErrorCode(409, 'Cette facture n\'a pas d\'échéancier');
    }

    $echeance = new EcheanceDevis();
    if (!$echeance->get($numeroDevis, $no)) {
        ErrorCode(404, "Échéance $no introuvable pour cette facture");
    }
    if ($echeance->statut->value === 'Payée') {
        ErrorCode(409, "L'échéance $no est déjà payée");
    }
    try {
        $paiement = new Paiement();
        $paiement->Validate('numero_devis', $numeroDevis);
        $paiement->Validate('no_echeance', $no);
        $paiement->Validate('numero_facture', $numero);
        $paiement->Validate('date_paiement', $datePaiement);
        $paiement->Validate('montant', (string) $echeance->montant->value);
        $paiement->Validate('moyen', $moyen);
        $paiement->Validate('reference', $reference);
        $paiement->Validate('saisi_par', $_SESSION['employe']);
        $paiement->Insert();
    } catch (Throwable $ex) {
        db->rollback();
        if (strpos($ex->getMessage(), 'Duplicate') !== false) {
            ErrorCode(409, "L'échéance $no est déjà payée");
        }
        ErrorCode(500, 'Erreur lors de l\'enregistrement du paiement');
    }

    $echeance->Validate('statut', 'Payée');
    $echeance->Modify();

    // Reste-t-il des échéances à payer ?
    $reste = 0;
    // FOR UPDATE : lit l'état le plus récent, y compris un paiement simultané
    $numeroSql = preg_replace('/[^A-Z0-9-]/', '', $numeroDevis);
    $rows = db->getResult("SELECT montant, statut FROM echeance_devis WHERE numero_devis = '$numeroSql' AND Tenant_code = $tenantSql FOR UPDATE");
    foreach ($rows ?: [] as $r) {
        if ($r['statut'] !== 'Payée') {
            $reste += (int) $r['montant'];
        }
    }
    $statutFacture = $facture->statut->value;
    if ($reste === 0) {
        $facture->Validate('statut', 'Payée');
        $facture->Modify();
        $statutFacture = 'Payée';
    }
    db->commit();

    echo json_encode([
        'status'          => 200,
        'facture'         => $numero,
        'echeance_payee'  => (int) $no,
        'reste_a_payer'   => $reste,
        'statut_facture'  => $statutFacture,
    ], JSON_UNESCAPED_UNICODE);
});

// ══════════════════════════════════════════════════════════════
//  ENTREPRISE (informations de l'en-tête des documents)
// ══════════════════════════════════════════════════════════════

App::route('GET', '/entreprise', function () {
    $e = new CompanyInfo();
    if ($e->FindSet()) {
        echo $e;
    } else {
        echo '[]';
    }
});

App::route('POST', '/entreprise', function () {
    $data = enveloppeListe(lireDonnees());
    App::Insert(CompanyInfo::class, $data);
    db->commit();
});

// ══════════════════════════════════════════════════════════════
//  IMPRESSION PDF (devis et factures)
//  Nécessite le fichier  pdf/BienPdf.php  (et, facultatif, pdf/logo.png)
// ══════════════════════════════════════════════════════════════

// Valeur d'un champ qui peut ne pas exister encore dans la table (ex. : objet)
function champOptionnel($rec, $nom) {
    try {
        $f = @$rec->$nom;
        return is_object($f) ? (string) $f->value : '';
    } catch (Throwable $ex) {
        return '';
    }
}

// Informations de BIEN pour l'en-tête et le pied de page.
// Les valeurs vides s'impriment sous forme de points à compléter.
function lireEntreprise() {
    $res = [
        'nom' => 'BIEN', 'adresse' => '', 'ville' => '', 'pays' => '',
        'tel1' => '', 'tel2' => '', 'email' => '', 'site' => 'www.bien.ci',
        'rccm' => '', 'ncc' => '',
        'banque' => '',   // à compléter : nom de la banque de BIEN
        'iban'   => '',   // à compléter : numéro de compte ou IBAN
    ];
    $tenantCode = Table::getTenantCode();
    if ($tenantCode !== null && $tenantCode !== '') {
        $res['tenant_code'] = $tenantCode;
        $res['logo'] = __DIR__ . '/uploads/companies/' . $tenantCode . '/logo.png';
    }
    try {
        $e = new CompanyInfo();
        $rows = $e->FindSet();
        if ($rows) {
            $r = reset($rows);
            $correspondance = [
                'Company_name' => 'nom', 'Address' => 'adresse', 'Ville' => 'ville', 'Pays' => 'pays',
                'Telephone_mobile' => 'tel1', 'Telephone_fixe' => 'tel2', 'Email' => 'email',
                'Rccm' => 'rccm', 'Ncc' => 'ncc', 'Site' => 'site', 'Slogan' => 'slogan',
            ];
            foreach ($correspondance as $champ => $cle) {
                $v = trim((string) $r->$champ->value);
                if ($v !== '') {
                    $res[$cle] = $v;
                }
            }
            $capital = (float) $r->Capital->value;
            if ($capital > 0) {
                $res['capital'] = number_format($capital, 0, ',', ' ');
            }
            $tenantCode = Table::getTenantCode();
            if ($tenantCode !== null && $tenantCode !== '') {
                $logo = __DIR__ . '/uploads/companies/' . $tenantCode . '/logo.png';
                if (is_file($logo)) {
                    $res['logo'] = $logo;
                }
            }
        }
    } catch (Throwable $ex) {
        // l'en-tête s'imprimera avec des emplacements à compléter
    }

    // entreprise.php (à la racine) a le dernier mot : les valeurs non vides remplacent les autres
    $fichier = __DIR__ . '/entreprise.php';
    if (Table::getTenantCode() === null && is_file($fichier)) {
        $infos = include $fichier;
        if (is_array($infos)) {
            foreach ($infos as $cle => $valeur) {
                if (is_scalar($valeur) && trim((string) $valeur) !== '') {
                    $res[$cle] = trim((string) $valeur);
                }
            }
        }
    }
    return $res;
}

// Informations du client 
function infosClient($code) {
    $res = ['code' => $code, 'nom' => '', 'adresse' => '', 'telephone' => '', 'email' => ''];
    $c = new Client();
    if ($c->get($code)) {
        $res['nom']       = (string) $c->Nom->value;
        $res['adresse']   = (string) $c->adresse->value;
        $res['telephone'] = (string) $c->telephone->value;
        $res['email']     = (string) $c->email->value;
    }
    return $res;
}

// Lignes d'un devis ou d'une facture, avec l'unité du produit
function lignesPourPdf($classe, $champCle, $numero) {
    $res = [];
    $l = new $classe();
    $l->setRange($champCle, $numero);
    $rows = $l->FindSet();
    if ($rows) {
        $unites = [];
        foreach ($rows as $r) {
            $code = $r->code_produit->value;
            if (!isset($unites[$code])) {
                $p = new Produit();
                $unites[$code] = $p->get($code) ? (string) $p->unite->value : '';
            }
            $uniteLigne = (string) $r->unite->value;
            $res[] = [
                'no'          => (int) $r->no_ligne->value,
                'categorie'   => (string) $r->categorie->value,
                'designation' => (string) $r->designation->value,
                'quantite'    => $r->quantite->value,
                'unite'       => $uniteLigne !== '' ? $uniteLigne : $unites[$code],
                'prix'        => (int) $r->prix_unitaire->value,
                'total'       => (int) $r->total_ligne->value,
                'type'        => ((string) $r->type_ligne->value) !== '' ? (string) $r->type_ligne->value : 'LIGNE',
                'section_no'  => max(1, (int) $r->section_no->value),
                'section_type' => ((string) $r->section_type->value) !== '' ? (string) $r->section_type->value : 'MO',
                'section_titre'   => (string) $r->section_titre->value,
                'section_libelle' => (string) $r->section_libelle->value,
                'section_note'    => (string) $r->section_note->value,
                'section_continue' => (int) $r->section_continue->value,
                'bloc_no'     => (int) $r->bloc_no->value,
            ];
        }
    }
    return $res;
}

// Échéances d'un devis
function echeancesPourPdf($numeroDevis) {
    $res = [];
    $e = new EcheanceDevis();
    $e->setRange('numero_devis', $numeroDevis);
    $rows = $e->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res[] = [
                'no'          => (int) $r->no_echeance->value,
                'libelle'     => (string) $r->libelle->value,
                'pourcentage' => (int) $r->pourcentage->value,
                'montant'     => (int) $r->montant->value,
                'date_prevue' => (string) $r->date_prevue->value,
                'statut'      => (string) $r->statut->value,
                'base_type'   => (string) $r->base_type->value,
            ];
        }
    }
    return $res;
}

// Envoie le PDF au navigateur (?telecharger=1 pour forcer le téléchargement)
function envoyerPdf($pdf, $nomFichier) {
    $contenu = $pdf->Output('S');
    // Écarte les lignes vides émises par certains fichiers : elles tronquaient la fin du PDF
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $mode = isset($_GET['telecharger']) ? 'attachment' : 'inline';
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $mode . '; filename="' . $nomFichier . '"');
    header('Content-Length: ' . strlen($contenu));
    echo $contenu;
}

//  PDF d'un devis 
App::route('GET', '/devis/{numero}/pdf', function ($numero) {
    $numero = urldecode($numero);
    if (!preg_match('/^DEV-\d{4}-\d{3,}$/', $numero)) {
        ErrorCode(400, 'Numéro de devis invalide');
    }
    $devis = new Devis();
    if (!$devis->get($numero)) {
        ErrorCode(404, "Devis '$numero' introuvable");
    }
    $codeClient = (string) $devis->code_client->value;
    $doc = [
        'type'           => 'DEVIS',
        'numero'         => $numero,
        'date'           => (string) $devis->date_devis->value,
        'date_limite'    => (string) $devis->date_validite->value,
        'libelle_limite' => 'Valable jusqu\'au',
        'statut'         => (string) $devis->statut->value,
        'mode_paiement'  => (string) $devis->mode_paiement->value,
        'objet'          => champOptionnel($devis, 'objet'),
        'delai_realisation' => champOptionnel($devis, 'delai_realisation'),
        'total_ht'       => (int) $devis->total_ht->value,
        'tva'            => (int) $devis->montant_tva->value,
        'ttc'            => (int) $devis->total_ttc->value,
        'taux_tva'       => tauxTvaDocument($devis),
        'remise_pourcentage' => (int) $devis->remise_pourcentage->value,
        'montant_remise' => (int) $devis->montant_remise->value,
        'recap_detail'   => (int) $devis->recap_detail->value,
        'lignes'         => lignesPourPdf('LigneDevis', 'numero_devis', $numero),
        'echeances'      => echeancesPourPdf($numero),
    ];
    require_once('pdf/BienPdf.php');
    envoyerPdf(BienPdf::creer($doc, infosClient($codeClient), lireEntreprise()), 'Devis-' . $numero . '.pdf');
});

//  PDF d'une facture 
App::route('GET', '/factures/{numero}/pdf', function ($numero) {
    $numero = urldecode($numero);
    if (!preg_match('/^FAC-\d{4}-\d{3,}$/', $numero)) {
        ErrorCode(400, 'Numéro de facture invalide');
    }
    $facture = new Facture();
    if (!$facture->get($numero)) {
        ErrorCode(404, "Facture '$numero' introuvable");
    }
    $numeroDevis = (string) $facture->numero_devis->value;
    $echeances = ($numeroDevis !== '') ? echeancesPourPdf($numeroDevis) : [];
    $reste = 0;
    foreach ($echeances as $e) {
        if ($e['statut'] !== 'Payée') {
            $reste += $e['montant'];
        }
    }
    $mode = '';
    $objet = '';
    if ($numeroDevis !== '') {
        $d = new Devis();
        if ($d->get($numeroDevis)) {
            $mode  = (string) $d->mode_paiement->value;
            $objet = champOptionnel($d, 'objet');
        }
    }
    $dateEcheance = (string) $facture->date_echeance->value;
    $doc = [
        'type'           => 'FACTURE',
        'numero'         => $numero,
        'date'           => (string) $facture->date_facture->value,
        'date_limite'    => $dateEcheance,
        'libelle_limite' => 'Échéance',
        'statut'         => statutAffiche((string) $facture->statut->value, $dateEcheance),
        'mode_paiement'  => $mode,
        'objet'          => $objet,
        'devis_origine'  => $numeroDevis,
        'total_ht'       => (int) $facture->total_ht->value,
        'tva'            => (int) $facture->montant_tva->value,
        'ttc'            => (int) $facture->total_ttc->value,
        'taux_tva'       => tauxTvaDocument($facture),
        'remise_pourcentage' => (int) $facture->remise_pourcentage->value,
        'montant_remise' => (int) $facture->montant_remise->value,
        'recap_detail'   => (int) $facture->recap_detail->value,
        'lignes'         => lignesPourPdf('LigneFacture', 'numero_facture', $numero),
        'echeances'      => $echeances,
    ];
    if ($echeances) {
        $doc['reste_a_payer'] = $reste;
    }
    require_once('pdf/BienPdf.php');
    envoyerPdf(BienPdf::creer($doc, infosClient((string) $facture->code_client->value), lireEntreprise()), 'Facture-' . $numero . '.pdf');
});
?>