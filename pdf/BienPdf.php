<?php
//  Impression en pdf des devis et des factures 
//  Utilise FPDF avec les polices standard
if (!class_exists('FPDF')) {
    require_once('vendor/Libs/FPDF/fpdf.php');
}

// on convertit les textes avant de les écrire
function pdfLatin($s) {
    $s = (string) $s;
    if ($s === '' || !preg_match('//u', $s)) {
        return $s;                 
    }
    if (function_exists('iconv')) {
        $r = @iconv('UTF-8', 'windows-1252//TRANSLIT', $s);
        if ($r !== false) return $r;
    }
    return function_exists('mb_convert_encoding') ? mb_convert_encoding($s, 'Windows-1252', 'UTF-8') : $s;
}

// ── Mise en forme 

function pdfMontant($n) {
    return number_format((float) $n, 0, ',', ' ') . ' FCFA';
}

function pdfNombre($n) {
    return number_format((float) $n, 0, ',', ' ');
}

function pdfQuantite($q) {
    $s = number_format((float) $q, 2, ',', ' ');
    return rtrim(rtrim($s, '0'), ',');
}

function pdfDate($d) {
    if (is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && $m[1] !== '0000') {
        return $m[3] . '/' . $m[2] . '/' . $m[1];
    }
    return '—';
}

// ── Montant en lettres

function pdfMoinsDeCent($n, $final) {
    $u = ['zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix',
          'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
    $d = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante'];
    if ($n < 20) {
        return $u[$n];
    }
    $diz = intdiv($n, 10);
    $uni = $n % 10;
    if ($diz <= 6) {
        if ($uni === 0) return $d[$diz];
        if ($uni === 1) return $d[$diz] . ' et un';
        return $d[$diz] . '-' . $u[$uni];
    }
    if ($diz === 7) {                       // 70 à 79 : soixante + 10 à 19
        if ($uni === 1) return 'soixante et onze';
        return 'soixante-' . $u[10 + $uni];
    }
    if ($diz === 8) {                       // 80 à 89
        if ($uni === 0) return $final ? 'quatre-vingts' : 'quatre-vingt';
        return 'quatre-vingt-' . $u[$uni];
    }
    return 'quatre-vingt-' . $u[10 + $uni]; // 90 à 99
}

function pdfMoinsDeMille($n, $final) {
    $u = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf'];
    $c = intdiv($n, 100);
    $reste = $n % 100;
    $txt = '';
    if ($c > 0) {
        $txt = ($c === 1) ? 'cent' : $u[$c] . ' cent';
        if ($c > 1 && $reste === 0 && $final) {
            $txt .= 's';
        }
    }
    if ($reste > 0) {
        $txt .= ($txt !== '' ? ' ' : '') . pdfMoinsDeCent($reste, $final);
    }
    return $txt;
}

function pdfEnLettres($n) {
    $n = (int) round($n);
    if ($n === 0) return 'zéro';
    $parts = [];
    $milliards = intdiv($n, 1000000000);
    $n %= 1000000000;
    $millions = intdiv($n, 1000000);
    $n %= 1000000;
    $milliers = intdiv($n, 1000);
    $reste = $n % 1000;
    if ($milliards > 0) {
        $parts[] = pdfMoinsDeMille($milliards, true) . ' milliard' . ($milliards > 1 ? 's' : '');
    }
    if ($millions > 0) {
        $parts[] = pdfMoinsDeMille($millions, true) . ' million' . ($millions > 1 ? 's' : '');
    }
    if ($milliers > 0) {
        $parts[] = ($milliers === 1) ? 'mille' : pdfMoinsDeMille($milliers, false) . ' mille';
    }
    if ($reste > 0) {
        $parts[] = pdfMoinsDeMille($reste, true);
    }
    return implode(' ', $parts);
}

// ── Le document PDF 

class BienPdf extends FPDF
{
    public $ent = [];        // informations de l'entreprise
    public $typeDoc = '';    // DEVIS ou FACTURE
    public $numeroDoc = '';

    // Couleurs du logo de BIEN 
    const MARINE = [42, 46, 80];
    const BLEU   = [82, 174, 247];
    const JAUNE  = [229, 196, 0];
    const FOND   = [243, 246, 251];
    const GRIS   = [95, 100, 115];

    // ─ Conversion automatique des textes
    function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
    {
        parent::Cell($w, $h, pdfLatin($txt), $border, $ln, $align, $fill, $link);
    }

    function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false)
    {
        parent::MultiCell($w, $h, pdfLatin($txt), $border, $align, $fill);
    }

    function GetStringWidth($s)
    {
        return parent::GetStringWidth(pdfLatin($s));
    }

    // ─ Création complète d'un document 
    public static function creer(array $doc, array $client, array $entreprise)
    {
        $pdf = new BienPdf('P', 'mm', 'A4');
        $pdf->ent = $entreprise;
        $pdf->typeDoc = $doc['type'];
        $pdf->numeroDoc = $doc['numero'];
        $pdf->SetTitle($doc['type'] . ' ' . $doc['numero'], true);
        $pdf->SetAuthor($entreprise['nom'] ?? 'BIEN', true);
        $pdf->SetMargins(15, 12, 15);
        $pdf->SetAutoPageBreak(true, 34);
        $pdf->AliasNbPages();
        $pdf->AddPage();
        $pdf->corps($doc, $client);
        return $pdf;
    }

    // ─ information de l'entreprise, ou emplacement à compléter ─
    private function val($cle)
    {
        $v = trim((string) ($this->ent[$cle] ?? ''));
        return $v !== '' ? $v : '………………';
    }

    private function couleurTexte($c) { $this->SetTextColor($c[0], $c[1], $c[2]); }
    private function couleurFond($c)  { $this->SetFillColor($c[0], $c[1], $c[2]); }
    private function couleurTrait($c) { $this->SetDrawColor($c[0], $c[1], $c[2]); }

    private function trouverLogo()
    {
        foreach (['pdf/logo.png', 'pdf/logo.jpg', 'pdf/logo.jpeg'] as $f) {
            if (is_file($f)) return $f;
        }
        return null;
    }

    // ─ En tête 
    function Header()
    {
        $e = $this->ent;
        $x = 15;
        $logo = $this->trouverLogo();
        $largeurLogo = 36;
        if ($logo) {
            $dim = @getimagesize($logo);
            if ($dim && $dim[1] > 0) {
                $largeurLogo = min(48, 20 * $dim[0] / $dim[1]);
            }
            $this->Image($logo, $x, 12, $largeurLogo, 0);
        } else {
            //  logo
            $this->couleurTrait([190, 195, 205]);
            $this->SetLineWidth(0.3);
            $this->Rect($x, 12, $largeurLogo, 20);
            $this->SetFont('Helvetica', '', 7.5);
            $this->couleurTexte([150, 155, 165]);
            $this->SetXY($x, 19);
            $this->Cell($largeurLogo, 4, 'LOGO DE BIEN', 0, 2, 'C');
            $this->Cell($largeurLogo, 4, '(pdf/logo.png)', 0, 0, 'C');
        }

        $xt = $x + $largeurLogo + 5;
        $this->SetXY($xt, 12);
        $this->SetFont('Helvetica', 'B', 13);
        $this->couleurTexte(self::MARINE);
        $this->Cell(100, 6, $e['nom'] ?? 'BIEN', 0, 2);
        $this->SetFont('Helvetica', '', 8);
        $this->couleurTexte(self::GRIS);
        $adresse = trim(($e['adresse'] ?? '') . ((($e['adresse'] ?? '') !== '' && ($e['ville'] ?? '') !== '') ? ', ' : '') . ($e['ville'] ?? ''));
        if (($e['pays'] ?? '') !== '') $adresse .= ($adresse !== '' ? ', ' : '') . $e['pays'];
        $this->Cell(100, 4.2, $adresse !== '' ? $adresse : 'Adresse : ………………', 0, 2);
        $tels = trim(($e['tel1'] ?? '') . ((($e['tel1'] ?? '') !== '' && ($e['tel2'] ?? '') !== '') ? ' / ' : '') . ($e['tel2'] ?? ''));
        $this->Cell(100, 4.2, 'Tél : ' . ($tels !== '' ? $tels : '………………'), 0, 2);
        $contact = trim(($e['email'] ?? '') . ((($e['email'] ?? '') !== '' && ($e['site'] ?? '') !== '') ? '  ·  ' : '') . ($e['site'] ?? ''));
        $this->Cell(100, 4.2, $contact !== '' ? $contact : 'E-mail : ………………', 0, 2);

        // Titre du document, à droite
        $this->SetXY(120, 12);
        $this->SetFont('Helvetica', 'B', 24);
        $this->couleurTexte(self::MARINE);
        $this->Cell(75, 11, $this->typeDoc, 0, 2, 'R');
        $this->SetFont('Helvetica', '', 11);
        $this->couleurTexte(self::GRIS);
        $this->Cell(75, 6, 'N° ' . $this->numeroDoc, 0, 0, 'R');

    
        $this->SetLineWidth(0.8);
        $this->couleurTrait(self::BLEU);
        $this->Line(15, 37, 195, 37);
        $this->couleurTrait(self::JAUNE);
        $this->Line(15, 37, 45, 37);
        $this->SetLineWidth(0.2);
        $this->SetY(43);
    }

    // ─ Pied de page : mentions légales a mettre  ─
    function Footer()
    {
        $this->SetY(-29);
        $this->couleurTrait([200, 205, 215]);
        $this->SetLineWidth(0.2);
        $this->Line(15, $this->GetY(), 195, $this->GetY());
        $this->Ln(1.5);
        $this->SetFont('Helvetica', '', 7.5);
        $this->couleurTexte(self::GRIS);
        $nom = $this->ent['nom'] ?? 'BIEN';
        $this->Cell(180, 3.8, $nom . '  ·  Forme juridique : ' . $this->val('forme') . '  ·  Capital : ' . $this->val('capital') . ' FCFA', 0, 2, 'C');
        $this->Cell(180, 3.8, 'RCCM : ' . $this->val('rccm') . '  ·  N° compte contribuable : ' . $this->val('ncc') . '  ·  Centre des impôts : ' . $this->val('centre_impot'), 0, 2, 'C');
        $this->Cell(180, 3.8, $this->val('adresse') . ', ' . ($this->ent['ville'] ?? '') . '  ·  ' . ($this->ent['site'] ?? ''), 0, 2, 'C');
        $this->Cell(180, 3.8, 'Page ' . $this->PageNo() . ' / {nb}', 0, 0, 'C');
    }

    // ─ Découpage d'un texte en lignes de largeur donnée ─
    private function lignesTexte($texte, $largeur)
    {
        $mots = preg_split('/\s+/u', trim((string) $texte));
        $lignes = [];
        $cur = '';
        foreach ($mots as $m) {
            $essai = ($cur === '') ? $m : $cur . ' ' . $m;
            if ($this->GetStringWidth($essai) <= $largeur) {
                $cur = $essai;
            } else {
                if ($cur !== '') $lignes[] = $cur;
                $cur = $m;
            }
        }
        if ($cur !== '') $lignes[] = $cur;
        return $lignes ?: [''];
    }

    private function boite($x, $y, $w, $titre, array $lignes, $hauteur, $premiereGras = true)
    {
        $this->couleurFond(self::FOND);
        $this->couleurTrait([225, 229, 238]);
        $this->Rect($x, $y, $w, $hauteur, 'DF');
        $this->SetXY($x + 3, $y + 2);
        $this->SetFont('Helvetica', 'B', 8);
        $this->couleurTexte(self::BLEU);
        $this->Cell($w - 6, 4, function_exists('mb_strtoupper') ? mb_strtoupper($titre, 'UTF-8') : strtoupper($titre), 0, 2);
        $this->SetFont('Helvetica', '', 9);
        $this->couleurTexte(self::MARINE);
        foreach ($lignes as $i => $l) {
            $this->SetFont('Helvetica', ($i === 0 && $premiereGras) ? 'B' : '', 9);
            $this->SetX($x + 3);
            $this->Cell($w - 6, 4.8, $l, 0, 2);
        }
    }

    private function enteteTableau(array $cols, array $titres, array $alignes)
    {
        $this->couleurFond(self::MARINE);
        $this->couleurTexte([255, 255, 255]);
        $this->SetFont('Helvetica', 'B', 8.5);
        $this->SetX(15);
        foreach ($cols as $i => $w) {
            $this->Cell($w, 7, $titres[$i], 0, 0, $alignes[$i], true);
        }
        $this->Ln();
    }

    private function verifierPlace($hauteur)
    {
        if ($this->GetY() + $hauteur > $this->PageBreakTrigger) {
            $this->AddPage();
            return true;
        }
        return false;
    }

    // ─ Corps du document ─
    private function corps(array $doc, array $client)
    {
        $estDevis = ($doc['type'] === 'DEVIS');
        $y = $this->GetY();

        // Bloc client (gauche) et bloc informations (droite)
        $lc = [$client['nom'] !== '' ? $client['nom'] : $client['code']];
        if (($client['code'] ?? '') !== '') $lc[] = 'Code client : ' . $client['code'];
        if (($client['adresse'] ?? '') !== '') $lc[] = $client['adresse'];
        if (($client['telephone'] ?? '') !== '') $lc[] = 'Tél : ' . $client['telephone'];
        if (($client['email'] ?? '') !== '') $lc[] = $client['email'];

        $modes = ['TOTALITE' => 'Paiement total avant les travaux', 'AVANCE' => 'Avance, puis solde', 'ETAPES' => 'Paiement par étapes'];
        $li = ['Date : ' . pdfDate($doc['date'])];
        $li[] = $doc['libelle_limite'] . ' : ' . pdfDate($doc['date_limite']);
        if (!$estDevis && ($doc['devis_origine'] ?? '') !== '') $li[] = 'Devis d\'origine : ' . $doc['devis_origine'];
        if (($doc['mode_paiement'] ?? '') !== '' && isset($modes[$doc['mode_paiement']])) $li[] = 'Règlement : ' . $modes[$doc['mode_paiement']];
        if (($doc['statut'] ?? '') !== '') $li[] = 'Statut : ' . $doc['statut'];

        $hauteur = 8 + 4.8 * max(count($lc), count($li)) + 2;
        $this->boite(15, $y, 88, 'Client', $lc, $hauteur);
        $this->boite(107, $y, 88, 'Informations', $li, $hauteur, false);
        $this->SetY($y + $hauteur + 4);

        if (($doc['objet'] ?? '') !== '') {
            $this->SetFont('Helvetica', 'B', 9.5);
            $this->couleurTexte(self::MARINE);
            $this->SetX(15);
            $this->MultiCell(180, 5, 'Objet : ' . $doc['objet']);
            $this->Ln(2);
        }

        // Tableau des lignes
        $cols = [10, 88, 22, 30, 30];
        $titres = ['N°', 'Désignation', 'Quantité', 'Prix unitaire', 'Total'];
        $alignes = ['C', 'L', 'C', 'R', 'R'];
        $this->enteteTableau($cols, $titres, $alignes);
        $zebra = false;
        $categorieCourante = null;
        foreach ($doc['lignes'] as $l) {
            $categorie = trim((string) ($l['categorie'] ?? ''));
            if ($categorie !== '' && $categorie !== $categorieCourante) {
                if ($this->verifierPlace(8)) {
                    $this->enteteTableau($cols, $titres, $alignes);
                }
                $this->couleurFond(self::FOND);
                $this->couleurTexte(self::MARINE);
                $this->SetFont('Helvetica', 'B', 9);
                $this->SetX(15);
                $this->Cell(180, 8, $categorie, 0, 1, 'L', true);
                $zebra = false;
            }
            $categorieCourante = $categorie;
            $this->SetFont('Helvetica', '', 9);
            $lignes = $this->lignesTexte($l['designation'], $cols[1] - 4);
            $h = max(7, 4.6 * count($lignes) + 3);
            if ($this->verifierPlace($h)) {
                $this->enteteTableau($cols, $titres, $alignes);
            }
            $this->SetFont('Helvetica', '', 9);
            $yl = $this->GetY();
            if ($zebra) {
                $this->couleurFond(self::FOND);
                $this->Rect(15, $yl, 180, $h, 'F');
            }
            $zebra = !$zebra;
            $this->couleurTexte(self::MARINE);
            $this->SetXY(15, $yl + 1.5);
            $this->Cell($cols[0], 4.6, $l['no'], 0, 0, 'C');
            foreach ($lignes as $i => $txt) {
                $this->SetXY(15 + $cols[0] + 2, $yl + 1.5 + 4.6 * $i);
                $this->Cell($cols[1] - 4, 4.6, $txt, 0, 0, 'L');
            }
            $xq = 15 + $cols[0] + $cols[1];
            $qte = pdfQuantite($l['quantite']) . (($l['unite'] ?? '') !== '' ? ' ' . $l['unite'] : '');
            $this->SetXY($xq, $yl + 1.5);
            $this->Cell($cols[2], 4.6, $qte, 0, 0, 'C');
            $this->Cell($cols[3] - 2, 4.6, pdfNombre($l['prix']), 0, 0, 'R');
            $this->Cell(2, 4.6, '', 0, 0);
            $this->Cell($cols[4] - 2, 4.6, pdfNombre($l['total']), 0, 0, 'R');
            $this->SetY($yl + $h);
        }
        $this->couleurTrait([200, 205, 215]);
        $this->Line(15, $this->GetY(), 195, $this->GetY());
        $this->Ln(4);

        // Totaux
        $this->verifierPlace(45);
        $yt = $this->GetY();
        $this->SetFont('Helvetica', '', 9.5);
        $this->couleurTexte(self::MARINE);
        $this->SetXY(125, $yt);
        $remise = (int) ($doc['montant_remise'] ?? 0);
        if ($remise > 0) {
            $this->Cell(35, 7, 'Sous-total HT', 0, 0, 'L');
            $this->Cell(35, 7, pdfMontant($doc['total_ht'] + $remise), 0, 1, 'R');
            $libelleRemise = 'Remise';
            if ((int) ($doc['remise_pourcentage'] ?? 0) > 0) {
                $libelleRemise .= ' (' . (int) $doc['remise_pourcentage'] . ' %)';
            }
            $this->SetX(125);
            $this->Cell(35, 7, $libelleRemise, 0, 0, 'L');
            $this->Cell(35, 7, '-' . pdfMontant($remise), 0, 1, 'R');
            $this->SetX(125);
        }
        $this->Cell(35, 7, 'Total HT', 0, 0, 'L');
        $this->Cell(35, 7, pdfMontant($doc['total_ht']), 0, 1, 'R');
        $this->SetX(125);
        $tauxTva = (int) ($doc['taux_tva'] ?? 18);
        $libelleTva = $tauxTva > 0 ? 'TVA (' . $tauxTva . ' %)' : 'TVA désactivée';
        $this->Cell(35, 7, $libelleTva, 0, 0, 'L');
        $this->Cell(35, 7, pdfMontant($doc['tva']), 0, 1, 'R');
        $this->couleurFond(self::MARINE);
        $this->couleurTexte([255, 255, 255]);
        $this->SetFont('Helvetica', 'B', 11);
        $this->SetX(125);
        $this->Cell(35, 9, 'TOTAL TTC', 0, 0, 'L', true);
        $this->Cell(35, 9, pdfMontant($doc['ttc']), 0, 1, 'R', true);
        $this->couleurTrait(self::JAUNE);
        $this->SetLineWidth(0.8);
        $this->Line(125, $this->GetY(), 195, $this->GetY());
        $this->SetLineWidth(0.2);
        $this->Ln(5);

        // Montant en lettres
        $this->couleurTexte(self::GRIS);
        $this->SetFont('Helvetica', '', 8.5);
        $this->SetX(15);
        $phrase = 'Arrêté ' . ($estDevis ? 'le présent devis' : 'la présente facture') . ' à la somme de : '
            . pdfEnLettres($doc['ttc']) . ' francs CFA (TTC).';
        $this->MultiCell(180, 4.4, $phrase);
        $this->Ln(4);

        // Échéancier
        if (!empty($doc['echeances'])) {
            $this->verifierPlace(20 + 7 * count($doc['echeances']));
            $this->SetFont('Helvetica', 'B', 10);
            $this->couleurTexte(self::MARINE);
            $this->SetX(15);
            $this->Cell(180, 6, 'Échéancier de paiement', 0, 1);
            if ($estDevis) {
                $cols = [12, 88, 20, 35, 25];
                $titres = ['N°', 'Libellé', '%', 'Montant', 'Date prévue'];
                $alignes = ['C', 'L', 'C', 'R', 'C'];
            } else {
                $cols = [10, 62, 14, 36, 28, 30];
                $titres = ['N°', 'Libellé', '%', 'Montant', 'Date prévue', 'Statut'];
                $alignes = ['C', 'L', 'C', 'R', 'C', 'C'];
            }
            $this->enteteTableau($cols, $titres, $alignes);
            $zebra = false;
            foreach ($doc['echeances'] as $e) {
                $this->SetFont('Helvetica', '', 9);
                $this->couleurTexte(self::MARINE);
                $yl = $this->GetY();
                if ($zebra) {
                    $this->couleurFond(self::FOND);
                    $this->Rect(15, $yl, 180, 7, 'F');
                }
                $zebra = !$zebra;
                $this->SetXY(15, $yl);
                $this->Cell($cols[0], 7, $e['no'], 0, 0, 'C');
                $this->Cell($cols[1], 7, ' ' . $e['libelle'], 0, 0, 'L');
                $this->Cell($cols[2], 7, $e['pourcentage'] . ' %', 0, 0, 'C');
                $this->Cell($cols[3] - 2, 7, pdfMontant($e['montant']), 0, 0, 'R');
                $this->Cell(2, 7, '', 0, 0);
                $this->Cell($cols[4], 7, pdfDate($e['date_prevue']), 0, 0, 'C');
                if (!$estDevis) {
                    $paye = ($e['statut'] === 'Payée');
                    $this->couleurTexte($paye ? [20, 130, 70] : self::MARINE);
                    $this->SetFont('Helvetica', $paye ? 'B' : '', 9);
                    $this->Cell($cols[5], 7, $e['statut'], 0, 0, 'C');
                }
                $this->Ln();
            }
            if (!$estDevis && isset($doc['reste_a_payer'])) {
                $this->Ln(1.5);
                $this->SetFont('Helvetica', 'B', 10);
                $this->couleurTexte(self::MARINE);
                $this->SetX(125);
                $this->Cell(35, 7, 'Reste à payer', 0, 0, 'L');
                $this->Cell(35, 7, pdfMontant($doc['reste_a_payer']), 0, 1, 'R');
            }
            $this->Ln(4);
        }

        // Bas de page : accord du client (devis) ou règlement (facture)
        $this->verifierPlace(34);
        $yb = $this->GetY();
        if ($estDevis) {
            $this->boite(15, $yb, 88, 'Pour BIEN', ['Date, nom et signature'], 28, false);
            $this->boite(107, $yb, 88, 'Bon pour accord du client', ['Date, nom et signature'], 28, false);
        } else {
            $lignes = [
                'Banque : ' . $this->val('banque'),
                'N° de compte / IBAN : ' . $this->val('iban'),
                'Modes de règlement acceptés : ………………',
            ];
            $this->boite(15, $yb, 180, 'Coordonnées bancaires et règlement', $lignes, 8 + 4.8 * 3 + 2, false);
        }
    }
}
