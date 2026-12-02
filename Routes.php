<?php
/**
 * Routes.php — BabiSoft Framework
 * API REST complète — tous modules
 */

header('Content-Type: application/json; charset=utf-8');

// ══════════════════════════════════════════════════════════════
//  HOME
// ══════════════════════════════════════════════════════════════
App::route('GET', '/', function () {
    header('location: public/index.html');
});

//  OUTILS COMMUNS

define('TAUX_TVA', 18); 

// Transforme un enregistrement en tableau 
function bienChamps($rec, array $noms) {
    $r = [];
    foreach ($noms as $n) {
        $v = $rec->$n->value;
        // MySQL renvoie 0000-00-00 pour une date vide : on affiche une valeur vide
        $r[$n] = ($v === '0000-00-00' || $v === '0000-00-00 00:00:00') ? '' : $v;
    }
    return $r;
}

// protection contre l'injection SQL :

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

// Un code : lettres, chiffres, tiret et souligné, 20 caractères au plus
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

// Lit le JSON reçu et refuse les données  dangereuses
function lireDonnees() {
    $data = getSecureJsonInput();
    if (empty($data) || !is_array($data)) {
        ErrorCode(400, 'Données JSON manquantes ou invalides');
    }
    controleSaisie($data);
    return $data;
}

// attend une LISTE d'objets  on enveloppe un objet seul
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

// Prochain numéro d'un document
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

// Statut affiché d'une facture 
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
    App::Insert(Client::class, $data);
    db->commit();  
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
            $liste[] = bienChamps($r, ['numero', 'date_devis', 'code_client',
                'statut', 'mode_paiement', 'total_ht', 'montant_tva', 'total_ttc']);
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
        'statut', 'mode_paiement', 'objet', 'total_ht', 'montant_tva', 'total_ttc']);

    $res['lignes'] = [];
    $l = new LigneDevis();
    $l->setRange('numero_devis', $numero);
    $rows = $l->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res['lignes'][] = bienChamps($r, ['no_ligne', 'code_produit', 'designation',
                'quantite', 'prix_unitaire', 'total_ligne']);
        }
    }

    $res['echeances'] = [];
    $e = new EcheanceDevis();
    $e->setRange('numero_devis', $numero);
    $rows = $e->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res['echeances'][] = bienChamps($r, ['no_echeance', 'libelle',
                'pourcentage', 'montant', 'date_prevue', 'statut']);
        }
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
});

// ── Créer un devis 
App::route('POST', '/devis', function () {
    $data = lireDonnees();

    // 1. Contrôles de base
    $codeClient = $data['code_client'] ?? '';
    $lignes     = $data['lignes'] ?? [];
    $mode       = $data['mode_paiement'] ?? 'TOTALITE';
    $objet      = mb_substr((string) ($data['objet'] ?? ''), 0, 150);

    if (!codeValide($codeClient)) {
        ErrorCode(400, 'code_client obligatoire (lettres, chiffres, - et _, 20 caractères au plus)');
    }
    if (!is_array($lignes) || count($lignes) === 0) {
        ErrorCode(400, 'Un devis doit avoir au moins une ligne');
    }
    if (!in_array($mode, ['TOTALITE', 'AVANCE', 'ETAPES'], true)) {
        ErrorCode(400, 'mode_paiement doit être TOTALITE, AVANCE ou ETAPES');
    }
    $dateValidite = $data['date_validite'] ?? date('Y-m-d', strtotime('+30 days'));
    if (!dateValide($dateValidite) || $dateValidite < date('Y-m-d')) {
        ErrorCode(400, 'date_validite invalide (format AAAA-MM-JJ, date non passée)');
    }

    $client = new Client();
    if (!$client->get($codeClient)) {
        ErrorCode(404, "Client '$codeClient' introuvable");
    }

    // 2. Calcul des lignes et des totaux
    $lignesCalculees = [];
    $totalHt = 0;
    $i = 0;
    foreach ($lignes as $l) {
        $i++;
        if (!is_array($l)) {
            ErrorCode(400, "Ligne $i invalide");
        }
        $codeProduit = $l['code_produit'] ?? '';
        if (!codeValide($codeProduit)) {
            ErrorCode(400, "Ligne $i : code_produit invalide");
        }
        if (!is_numeric($l['quantite'] ?? null) || (float) $l['quantite'] <= 0) {
            ErrorCode(400, "Ligne $i : la quantité doit être un nombre supérieur à 0");
        }
        $quantite = (float) $l['quantite'];

        $produit = new Produit();
        if (!$produit->get($codeProduit)) {
            ErrorCode(404, "Ligne $i : produit '$codeProduit' introuvable");
        }
        $prix       = (int) $produit->prix_unitaire->value;
        $totalLigne = (int) round($quantite * $prix);
        $totalHt   += $totalLigne;

        $lignesCalculees[] = [
            'no_ligne'      => $i,
            'code_produit'  => $codeProduit,
            'designation'   => $produit->designation->value,
            'quantite'      => $quantite,
            'prix_unitaire' => $prix,
            'total_ligne'   => $totalLigne,
        ];
    }
    $tva = (int) round($totalHt * TAUX_TVA / 100);
    $ttc = $totalHt + $tva;

    // 3. Échéances de paiement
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
        // La dernière échéance prend le reste 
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

    // 4. Numéro du devis 
    $numero = prochainNumero(new Devis(), 'DEV');

    // 5. Enregistrement (tout ou rien)
    try {
        $devis = new Devis();
        $devis->Validate('numero',        $numero);
        $devis->Validate('date_devis',    date('Y-m-d'));
        $devis->Validate('date_validite', $dateValidite);
        $devis->Validate('code_client',   $codeClient);
        $devis->Validate('statut',        'Ouvert');
        $devis->Validate('mode_paiement', $mode);
        $devis->Validate('total_ht',      (string) $totalHt);
        $devis->Validate('montant_tva',   (string) $tva);
        $devis->Validate('total_ttc',     (string) $ttc);
        $devis->Insert();

        foreach ($lignesCalculees as $lc) {
            $ligne = new LigneDevis();
            $ligne->Validate('numero_devis',  $numero);
            $ligne->Validate('no_ligne',      (string) $lc['no_ligne']);
            $ligne->Validate('code_produit',  $lc['code_produit']);
            $ligne->Validate('designation',   $lc['designation']);
            $ligne->Validate('quantite',      (string) $lc['quantite']);
            $ligne->Validate('prix_unitaire', (string) $lc['prix_unitaire']);
            $ligne->Validate('total_ligne',   (string) $lc['total_ligne']);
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
        'total_ht'  => $totalHt,
        'tva'       => $tva,
        'total_ttc' => $ttc,
        'lignes'    => $lignesCalculees,
        'echeances' => $echeancesCalculees,
    ], JSON_UNESCAPED_UNICODE);
});

// ── Changer le statut d'un devis 
// Ouvert -> Validé -> Accepté ou Refusé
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
                'numero_devis', 'statut', 'total_ht', 'montant_tva', 'total_ttc']);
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
        'numero_devis', 'statut', 'total_ht', 'montant_tva', 'total_ttc']);
    $res['statut'] = statutAffiche($res['statut'], $res['date_echeance']);

    $res['lignes'] = [];
    $l = new LigneFacture();
    $l->setRange('numero_facture', $numero);
    $rows = $l->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            $res['lignes'][] = bienChamps($r, ['no_ligne', 'code_produit', 'designation',
                'quantite', 'prix_unitaire', 'total_ligne']);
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
                    'montant', 'date_prevue', 'statut']);
                if ($ech['statut'] !== 'Payée') {
                    $reste += (int) $ech['montant'];
                }
                $res['echeances'][] = $ech;
            }
        }
    }
    $res['reste_a_payer'] = $reste;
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

    $numeroFacture = prochainNumero(new Facture(), 'FAC');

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
        $facture->Insert();

        foreach ($lignes as $src) {
            $ligne = new LigneFacture();
            $ligne->Validate('numero_facture', $numeroFacture);
            $ligne->Validate('no_ligne',       (string) $src->no_ligne->value);
            $ligne->Validate('code_produit',   $src->code_produit->value);
            $ligne->Validate('designation',    $src->designation->value);
            $ligne->Validate('quantite',       (string) $src->quantite->value);
            $ligne->Validate('prix_unitaire',  (string) $src->prix_unitaire->value);
            $ligne->Validate('total_ligne',    (string) $src->total_ligne->value);
            $ligne->Insert();
        }

        db->commit();
    } catch (Throwable $ex) {
        db->rollback();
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
    $echeance->Validate('statut', 'Payée');
    $echeance->Modify();

    // Reste-t-il des échéances à payer 
    $reste = 0;
    $toutes = new EcheanceDevis();
    $toutes->setRange('numero_devis', $numeroDevis);
    $rows = $toutes->FindSet();
    if ($rows) {
        foreach ($rows as $r) {
            if ($r->statut->value !== 'Payée') {
                $reste += (int) $r->montant->value;
            }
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

//  ENTREPRISE (informations de l'en-tête des documents)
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


?>
