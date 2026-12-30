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
    public $docEntete = [];

    // Couleurs du logo 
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
        $pdf->docEntete = [
            'date' => $doc['date'] ?? '',
            'date_limite' => $doc['date_limite'] ?? '',
            'libelle_limite' => $doc['libelle_limite'] ?? '',
            'objet' => $doc['objet'] ?? '',
            'client' => $client['nom'] ?? '',
            'adresse_client' => $client['adresse'] ?? '',
            'telephone_client' => $client['telephone'] ?? '',
        ];
        $pdf->SetTitle($doc['type'] . ' ' . $doc['numero'], true);
        $pdf->SetAuthor($entreprise['nom'] ?? 'BIEN', true);
        $pdf->SetMargins(15, 12, 15);
        $pdf->SetAutoPageBreak(true, 29);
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
        $logoTenant = trim((string) ($this->ent['logo'] ?? ''));
        if ($logoTenant !== '' && is_file($logoTenant)) {
            return $logoTenant;
        }
        if (!empty($this->ent['tenant_code'])) {
            return null;
        }
        foreach (['pdf/logo.png', 'pdf/logo.jpg', 'pdf/logo.jpeg'] as $f) {
            if (is_file($f)) return $f;
        }
        return null;
    }

    private function dateEntete($date)
    {
        $d = DateTime::createFromFormat('!Y-m-d', (string) $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            return '';
        }
        $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $lieu = trim((string) ($this->ent['ville'] ?? ''));
        if ($lieu === '') {
            $adresse = trim((string) ($this->ent['adresse'] ?? ''));
            $lieu = trim(explode('/', $adresse)[0] ?? '');
        }
        $dateFormatee = (int) $d->format('j') . ' ' . $mois[(int) $d->format('n') - 1] . ' ' . $d->format('Y');
        return $lieu !== '' ? $lieu . ', le ' . $dateFormatee : 'Le ' . $dateFormatee;
    }

    // ─ En tête 
    function Header()
    {
        $logo = $this->trouverLogo();
        $this->SetLineWidth(0.25);
        $this->couleurTrait([120, 160, 220]);

        if ($this->PageNo() === 1) {
            if ($logo) {
                $this->Image($logo, 15, 10, 48, 0);
            } else {
                $this->Rect(15, 10, 48, 22);
                $this->SetFont('Helvetica', 'B', 16);
                $this->couleurTexte(self::MARINE);
                $this->SetXY(15, 17);
                $this->Cell(48, 6, 'BIEN', 0, 0, 'C');
            }

            $x = 112;
            $y = 10;
            $w = 83;
            $h = 25;
            $this->Rect($x, $y, $w, $h);
            $this->SetXY($x + 3, $y + 1.5);
            $this->SetFont('Helvetica', 'I', 8);
            $this->couleurTexte(self::MARINE);
            $date = $this->dateEntete($this->docEntete['date'] ?? '');
            if ($date !== '') $this->Cell($w - 6, 3.7, $date, 0, 2);
            foreach ([
                'Client : ' . ($this->docEntete['client'] ?? ''),
                'Adresse : ' . ($this->docEntete['adresse_client'] ?? ''),
                'Téléphone : ' . ($this->docEntete['telephone_client'] ?? ''),
            ] as $ligne) {
                $this->SetX($x + 3);
                $this->Cell($w - 6, 3.7, $ligne, 0, 2);
            }
            $limite = trim((string) ($this->docEntete['date_limite'] ?? ''));
            $limite = $limite !== '' ? ' · ' . strtolower((string) ($this->docEntete['libelle_limite'] ?? '')) . ' ' . pdfDate($limite) : '';
            $this->SetX($x + 3);
            $this->Cell($w - 6, 3.7, $this->typeDoc . ' N° ' . $this->numeroDoc . $limite, 0, 2);

            $objet = trim((string) ($this->docEntete['objet'] ?? ''));
            if ($objet !== '') {
                $texteObjet = 'OBJET : ' . $objet;
                $this->SetXY(15, 36);
                $this->SetFont('Helvetica', 'B', 9);
                $this->couleurTexte(self::MARINE);
                $this->Cell(180, 5, $texteObjet, 0, 0, 'L');
                $this->Line(15, 41, min(195, 15 + $this->GetStringWidth($texteObjet)), 41);
            }
            $this->couleurTrait(self::BLEU);
            $this->SetLineWidth(0.6);
            $this->Line(15, 45, 195, 45);
            $this->SetY(49);
        } else {
            if ($logo) $this->Image($logo, 15, 8, 32, 0);
            $this->SetFont('Helvetica', 'B', 9);
            $this->couleurTexte(self::MARINE);
            $this->SetXY(120, 10);
            $this->Cell(75, 5, $this->typeDoc . ' N° ' . $this->numeroDoc, 0, 0, 'R');
            $this->couleurTrait(self::BLEU);
            $this->Line(15, 28, 195, 28);
            $this->SetY(32);
        }
        $this->SetLineWidth(0.2);
    }

    // ─ Pied de page : mentions légales a mettre  ─
    function Footer()
    {
        $this->SetY(-25);
        $this->couleurTrait([200, 205, 215]);
        $this->SetLineWidth(0.2);
        $this->Line(15, $this->GetY(), 195, $this->GetY());
        $this->Ln(1.5);
        $this->SetFont('Helvetica', '', 7.8);
        $this->couleurTexte(self::GRIS);
        $adresse = trim((string) ($this->ent['adresse'] ?? ''));
        if (($this->ent['ville'] ?? '') !== '') $adresse .= ($adresse !== '' ? ' / ' : '') . $this->ent['ville'];
        $telephones = trim((string) ($this->ent['tel1'] ?? ''));
        if (($this->ent['tel2'] ?? '') !== '') $telephones .= ($telephones !== '' ? ' / ' : '') . $this->ent['tel2'];
        $this->Cell(180, 3.8, 'SIÈGE SOCIAL : ' . ($adresse !== '' ? $adresse : '………………') . '  ·  CEL : ' . ($telephones !== '' ? $telephones : '………………'), 0, 2, 'C');
        $this->Cell(180, 3.8, 'E-mail : ' . ($this->ent['email'] ?? '………………') . '  Site internet : ' . ($this->ent['site'] ?? '………………'), 0, 2, 'C');
        $slogan = trim((string) ($this->ent['slogan'] ?? ''));
        if ($slogan !== '') $this->Cell(180, 3.8, '« ' . $slogan . ' »', 0, 2, 'C');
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

    // Regroupe les lignes à plat : catégories > désignations > sous-titres (groupes) > lignes (anciens devis compris)
    public static function structurer(array $lignes)
    {
        $sections = [];
        $si = -1;
        $bi = -1;
        foreach ($lignes as $l) {
            $sn = max(1, (int) ($l['section_no'] ?? 1));
            if ($si < 0 || $sections[$si]['no'] !== $sn) {
                $sections[] = ['no' => $sn, 'type' => (string) ($l['section_type'] ?? 'MO'), 'titre' => (string) ($l['section_titre'] ?? ''),
                    'libelle' => ($l['section_libelle'] ?? '') !== '' ? $l['section_libelle'] : 'Total',
                    'note' => (string) ($l['section_note'] ?? ''), 'continue' => (int) ($l['section_continue'] ?? 0) === 1,
                    'blocs' => [], 'total' => 0];
                $si = count($sections) - 1;
                $bi = -1;
            }
            $cle = (int) ($l['bloc_no'] ?? 0) . '|' . ($l['categorie'] ?? '');
            if ($bi < 0 || $sections[$si]['blocs'][$bi]['cle'] !== $cle) {
                $sections[$si]['blocs'][] = ['cle' => $cle, 'titre' => (string) ($l['categorie'] ?? ''), 'groupes' => [], 'ens' => null, 'total' => 0];
                $bi = count($sections[$si]['blocs']) - 1;
            }
            $type = $l['type'] ?? 'LIGNE';
            $bloc = &$sections[$si]['blocs'][$bi];
            if ($type === 'ENS') {
                $bloc['ens'] = $l;
            } elseif ($type === 'TITRE') {
                $bloc['groupes'][] = ['titre' => (string) $l['designation'], 'lignes' => []];
            } else {
                if (!$bloc['groupes']) {
                    $bloc['groupes'][] = ['titre' => '', 'lignes' => []];
                }
                $bloc['groupes'][count($bloc['groupes']) - 1]['lignes'][] = $l;
            }
            $bloc['total'] += (int) $l['total'];
            unset($bloc);
            $sections[$si]['total'] += (int) $l['total'];
        }
        return $sections;
    }

    // Trace une série de rangs du tableau sur la page courante (cellules fusionnées comprises)
    private function tracerSegment(array $rangs, $y0, array $cols, $fusion, array &$etat)
    {
        $xD = 15 + $cols[0];
        $xU = $xD + $cols[1];
        $xQ = $xU + $cols[2];
        $xP = $xQ + $cols[3];
        $xM = $xP + $cols[4];
        $y = $y0;
        $groupes = [];
        $fusionPartielleFin = -1;
        $this->couleurTrait([120, 128, 150]);
        $this->SetLineWidth(0.2);
        foreach ($rangs as $indexRang => $r) {
            $h = $r['h'];
            if ($r['kind'] === 'titre') {
                $this->couleurFond([255, 255, 255]);
                $this->Rect(15, $y, 180, $h);
                $this->couleurTexte(self::MARINE);
                $this->SetFont('Helvetica', 'B', 9.5);
                $this->SetXY(15, $y + ($h - 5) / 2);
                $this->Cell(180, 5, $r['txt'][0], 0, 0, 'C');
            } else {
                $sous = ($r['kind'] === 'sous');
                if ($sous) {
                    $this->couleurFond([225, 229, 238]);
                    $this->Rect($xD, $y, $cols[1], $h, 'DF');
                } else {
                    $this->Rect($xD, $y, $cols[1], $h);
                }
                $this->couleurTexte(self::MARINE);
                $this->SetFont('Helvetica', $sous ? 'B' : '', 9);
                foreach ($r['txt'] as $k => $t) {
                    $this->SetXY($xD + 2, $y + 1.2 + 4.6 * $k);
                    $this->Cell($cols[1] - 4, 4.6, $t, 0, 0, 'L');
                }
                if (!$fusion) {
                    $sansPrix = $etat['ens'] !== null && $r['kind'] === 'ligne' && $r['l'] !== null && $r['l']['total'] <= 0;
                    if ($sansPrix) {
                        if ($indexRang > $fusionPartielleFin) {
                            $fin = $indexRang;
                            $hauteurFusion = $h;
                            for ($j = $indexRang + 1; $j < count($rangs); $j++) {
                                $suivant = $rangs[$j];
                                if ($suivant['kind'] !== 'ligne' || $suivant['l'] === null || $suivant['l']['total'] > 0) break;
                                $fin = $j;
                                $hauteurFusion += $suivant['h'];
                            }
                            $fusionPartielleFin = $fin;
                            foreach ([[$xU, 2], [$xQ, 3], [$xP, 4], [$xM, 5]] as $c) {
                                $this->Rect($c[0], $y, $cols[$c[1]], $hauteurFusion);
                            }
                            if (empty($etat['fusionPartielleDessinee'])) {
                                $etat['fusionPartielleDessinee'] = true;
                                $this->SetFont('Helvetica', 'B', 9);
                                $this->SetXY($xU, $y + $hauteurFusion / 2 - 2.3);
                                $this->Cell($cols[2], 4.6, 'ens', 0, 0, 'C');
                                $this->Cell($cols[3], 4.6, '1', 0, 0, 'C');
                                $this->Cell($cols[4], 4.6, pdfNombre($etat['ens']['prix']), 0, 0, 'C');
                                $this->Cell($cols[5], 4.6, pdfNombre($etat['ens']['total']), 0, 0, 'C');
                            }
                        }
                    } else {
                        foreach ([[$xU, 2], [$xQ, 3], [$xP, 4], [$xM, 5]] as $c) {
                            $this->Rect($c[0], $y, $cols[$c[1]], $h);
                        }
                    }
                    if (!$sansPrix && $r['kind'] === 'ligne' && $r['l'] !== null && $r['l']['total'] > 0) {
                        $this->SetFont('Helvetica', '', 9);
                        $this->SetXY($xU, $y + 1.2);
                        $this->Cell($cols[2], 4.6, $r['l']['unite'], 0, 0, 'C');
                        $this->Cell($cols[3], 4.6, pdfQuantite($r['l']['quantite']), 0, 0, 'C');
                        $this->Cell($cols[4] - 2, 4.6, pdfNombre($r['l']['prix']), 0, 0, 'R');
                        $this->Cell(2, 4.6, '', 0, 0);
                        $this->Cell($cols[5] - 2, 4.6, pdfNombre($r['l']['total']), 0, 0, 'R');
                    }
                }
                if ($r['g'] >= 0) {
                    if (!isset($groupes[$r['g']])) {
                        $groupes[$r['g']] = ['y1' => $y, 'y2' => $y + $h, 'num' => $r['num']];
                    } else {
                        $groupes[$r['g']]['y2'] = $y + $h;
                    }
                }
            }
            $y += $h;
        }
        // Numéros : une cellule par groupe, le numéro centré (écrit une seule fois même si le groupe change de page)
        foreach ($groupes as $g => $gr) {
            $this->couleurFond([255, 255, 255]);
            $this->Rect(15, $gr['y1'], $cols[0], $gr['y2'] - $gr['y1']);
            if (empty($etat['numeroDessine'][$gr['num']])) {
                $etat['numeroDessine'][$gr['num']] = true;
                $this->couleurTexte(self::MARINE);
                $this->SetFont('Helvetica', 'BI', 9);
                $this->SetXY(15, ($gr['y1'] + $gr['y2']) / 2 - 2.3);
                $this->Cell($cols[0], 4.6, $gr['num'], 0, 0, 'C');
            }
        }
        // Montant global : quatre cellules fusionnées sur tout le segment, valeurs centrées
        if ($fusion && $y > $y0) {
            $yDebut = $y0;
            if ($rangs && $rangs[0]['kind'] === 'titre') {
                $yDebut += $rangs[0]['h'];
            }
            if ($y > $yDebut) {
                foreach ([[$xU, 2], [$xQ, 3], [$xP, 4], [$xM, 5]] as $c) {
                    $this->Rect($c[0], $yDebut, $cols[$c[1]], $y - $yDebut);
                }
                if (empty($etat['fusionDessinee'])) {
                    $etat['fusionDessinee'] = true;
                    $this->couleurTexte(self::MARINE);
                    $this->SetFont('Helvetica', 'B', 9);
                    $yc = ($yDebut + $y) / 2 - 2.3;
                    $this->SetXY($xU, $yc);
                    $this->Cell($cols[2], 4.6, 'ens', 0, 0, 'C');
                    $this->Cell($cols[3], 4.6, '1', 0, 0, 'C');
                    $this->Cell($cols[4], 4.6, pdfNombre($etat['ens']['prix']), 0, 0, 'C');
                    $this->Cell($cols[5], 4.6, pdfNombre($etat['ens']['total']), 0, 0, 'C');
                }
            }
        }
        $this->SetY($y);
        return $y;
    }

    // ─ Corps du document ─
    private function corps(array $doc, array $client)
    {
        $estDevis = ($doc['type'] === 'DEVIS');
        $this->SetY(max($this->GetY(), 49));

        // Tableau des lignes : catégories > désignations > sous-titres > prestations (modèle YOUNAN / MSCK)
        $cols = [12, 78, 14, 18, 29, 29];
        $titres = ['N°', 'DÉSIGNATION', 'U', 'Qtés', 'Prix U.', 'MONTANT'];
        $alignes = ['C', 'C', 'C', 'C', 'C', 'C'];
        $numero = 0;
        $sections = self::structurer($doc['lignes']);
        foreach ($sections as $si => $sec) {
            if ($sec['titre'] !== '') {
                $this->verifierPlace(30);
                $this->SetFont('Helvetica', 'B', 10.5);
                $this->couleurTexte(self::MARINE);
                $this->SetX(15);
                $this->Cell(180, 8, $sec['titre'], 0, 1, 'C');
                $xs = 105 - $this->GetStringWidth($sec['titre']) / 2;
                $this->couleurTrait(self::MARINE);
                $this->Line($xs, $this->GetY() - 1.5, 195 - ($xs - 15), $this->GetY() - 1.5);
            }
            $this->verifierPlace(30);
            $this->enteteTableau($cols, $titres, $alignes);
            if ($si === 0 || !$sec['continue']) {
                $numero = 0;
            }
            foreach ($sec['blocs'] as $bloc) {
                $prixees = false;
                foreach ($bloc['groupes'] as $g) {
                    foreach ($g['lignes'] as $l) {
                        if ($l['total'] > 0) {
                            $prixees = true;
                        }
                    }
                }
                $ens = $bloc['ens'];
                $fusion = ($ens !== null && !$prixees);
                // Rangs du tableau pour cette désignation
                $this->SetFont('Helvetica', 'B', 9.5);
                $rangs = [['kind' => 'titre', 'h' => 7.5, 'txt' => [$bloc['titre'] !== '' ? $bloc['titre'] : 'Prestations'], 'g' => -1, 'num' => 0, 'l' => null]];
                $groupes = $bloc['groupes'];
                if (!$groupes && $ens !== null) {
                    $groupes[] = ['titre' => '', 'lignes' => [['designation' => 'Ensemble des prestations', 'total' => 0, 'quantite' => 0, 'unite' => '', 'prix' => 0]]];
                }
                foreach ($groupes as $gi => $g) {
                    $numero++;
                    if ($g['titre'] !== '') {
                        $this->SetFont('Helvetica', 'B', 9);
                        $rangs[] = ['kind' => 'sous', 'h' => max(6.5, 4.6 * count($this->lignesTexte($g['titre'], $cols[1] - 4)) + 2.5),
                            'txt' => $this->lignesTexte($g['titre'], $cols[1] - 4), 'g' => $numero, 'num' => $numero, 'l' => null];
                    }
                    foreach ($g['lignes'] as $l) {
                        $this->SetFont('Helvetica', '', 9);
                        $t = $this->lignesTexte($l['designation'], $cols[1] - 4);
                        $rangs[] = ['kind' => 'ligne', 'h' => max(6.5, 4.6 * count($t) + 2.5), 'txt' => $t, 'g' => $numero, 'num' => $numero, 'l' => $l];
                    }
                }
                // Mise en pages : on ne coupe une désignation que si elle dépasse une page
                $hauteurTotale = array_sum(array_column($rangs, 'h'));
                if ($this->GetY() + $hauteurTotale > $this->PageBreakTrigger && $hauteurTotale <= $this->PageBreakTrigger - 45) {
                    $this->AddPage();
                    $this->enteteTableau($cols, $titres, $alignes);
                }
                $etat = ['numeroDessine' => [], 'fusionDessinee' => false, 'fusionPartielleDessinee' => false, 'ens' => $ens !== null ? ['prix' => $ens['prix'], 'total' => $ens['total']] : null];
                $segment = [];
                $yDebut = $this->GetY();
                $hSeg = 0;
                foreach ($rangs as $r) {
                    if ($segment && $yDebut + $hSeg + $r['h'] > $this->PageBreakTrigger) {
                        $this->tracerSegment($segment, $yDebut, $cols, $fusion, $etat);
                        $this->AddPage();
                        $this->enteteTableau($cols, $titres, $alignes);
                        $segment = [];
                        $yDebut = $this->GetY();
                        $hSeg = 0;
                    }
                    $segment[] = $r;
                    $hSeg += $r['h'];
                }
                if ($segment) {
                    $this->tracerSegment($segment, $yDebut, $cols, $fusion, $etat);
                }
            }
            // Total de la catégorie
            $this->verifierPlace(10);
            $y = $this->GetY();
            $this->couleurFond([225, 229, 238]);
            $this->couleurTrait([120, 128, 150]);
            $this->Rect(15, $y, 180, 7.5, 'DF');
            $this->couleurTexte(self::MARINE);
            $this->SetFont('Helvetica', 'B', 9.5);
            $this->SetXY(15, $y + 1.4);
            $this->Cell(180 - $cols[5] - 2, 4.8, $sec['libelle'], 0, 0, 'R');
            $this->SetXY(15 + 180 - $cols[5], $y + 1.4);
            $this->Cell($cols[5] - 2, 4.8, $sec['total'] > 0 ? pdfNombre($sec['total']) : '-', 0, 0, 'R');
            $this->SetY($y + 7.5);
            if ($sec['note'] !== '') {
                $this->SetFont('Helvetica', 'B', 8.5);
                $this->SetTextColor(190, 30, 30);
                $this->SetX(15);
                $this->MultiCell(180, 4.6, 'N B : ' . $sec['note']);
            }
            $this->Ln(5);
        }

        // Devis récapitulatif : un total par nature, puis le montant total
        $mo = null;
        $fo = null;
        $autres = [];
        foreach ($sections as $sec) {
            if ($sec['type'] === 'FOURNITURE') {
                $fo = ($fo ?? 0) + $sec['total'];
            } elseif ($sec['type'] === 'AUTRE') {
                $autres[] = $sec;
            } else {
                $mo = ($mo ?? 0) + $sec['total'];
            }
        }
        $lignesRecap = [];
        if ($mo !== null) {
            $lignesRecap[] = ['Total main d\'œuvre', $mo];
        }
        if ($fo !== null) {
            $lignesRecap[] = ['Total fourniture', $fo];
        }
        foreach ($autres as $sec) {
            $lignesRecap[] = [preg_replace('/^Sous total/i', 'Total', $sec['libelle']), $sec['total']];
        }
        if ($lignesRecap) {
            $this->verifierPlace(14 + 7.5 * count($lignesRecap));
            $this->SetFont('Helvetica', 'B', 10);
            $this->couleurTexte(self::MARINE);
            $this->SetX(15);
            $this->Cell(180, 8, ($estDevis ? 'DEVIS RÉCAPITULATIF' : 'FACTURE RÉCAPITULATIVE'), 0, 1, 'C');
            $this->couleurTrait([120, 128, 150]);
            foreach ($lignesRecap as $lr) {
                $y = $this->GetY();
                $this->Rect(15, $y, 180, 7.5);
                $this->Rect(15 + 180 - 45, $y, 45, 7.5);
                $this->SetFont('Helvetica', 'B', 9.5);
                $this->couleurTexte(self::MARINE);
                $this->SetXY(15, $y + 1.4);
                $this->Cell(180 - 47, 4.8, $lr[0], 0, 0, 'C');
                $this->SetXY(15 + 180 - 45, $y + 1.4);
                $this->Cell(43, 4.8, $lr[1] > 0 ? pdfMontant($lr[1]) : '-', 0, 0, 'R');
                $this->SetY($y + 7.5);
            }
            $this->Ln(5);
        }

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
        $tauxTva = (int) ($doc['taux_tva'] ?? 18);
        if ($tauxTva > 0) {
            $this->SetX(125);
            $this->Cell(35, 7, 'TVA (' . $tauxTva . ' %)', 0, 0, 'L');
            $this->Cell(35, 7, pdfMontant($doc['tva']), 0, 1, 'R');
        }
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

        // Conditions de vente (devis) : délai et règlement par nature, comme sur les modèles
        $conditionsVente = false;
        if ($estDevis && !empty($doc['echeances'])) {
            $conditionsVente = ($doc['echeances'][0]['base_type'] ?? '') !== '';
        }
        if ($conditionsVente) {
            $noms = ['FOURNITURE' => 'Fourniture', 'MO' => 'Main d\'œuvre', 'AUTRE' => 'Autres prestations'];
            $lignesCv = [];
            if (trim((string) ($doc['delai_realisation'] ?? '')) !== '') {
                $lignesCv[] = ['Réalisation des travaux : ' . trim($doc['delai_realisation']), null];
            }
            $vu = [];
            $premier = true;
            foreach ($doc['echeances'] as $e) {
                $texte = '';
                if (!isset($vu[$e['base_type']])) {
                    $vu[$e['base_type']] = true;
                    $texte = ($premier ? 'Conditions de règlement : ' : '') . ($noms[$e['base_type']] ?? '') . ' ';
                }
                $premier = false;
                $lignesCv[] = [$texte . $e['pourcentage'] . ' % ' . $e['libelle'] . ' soit :', $e['montant']];
            }
            $hauteur = 12;
            $this->SetFont('Helvetica', '', 9);
            $mises = [];
            foreach ($lignesCv as $lc) {
                $t = $this->lignesTexte($lc[0], 131);
                $mises[] = [$t, max(6.5, 4.6 * count($t) + 2.5)];
                $hauteur += end($mises)[1];
            }
            $this->verifierPlace($hauteur);
            $this->SetFont('Helvetica', 'B', 10);
            $this->couleurTexte(self::MARINE);
            $this->SetX(15);
            $this->Cell(180, 7, 'CONDITIONS DE VENTE', 0, 1, 'C');
            $xs = 105 - $this->GetStringWidth('CONDITIONS DE VENTE') / 2;
            $this->couleurTrait(self::MARINE);
            $this->Line($xs, $this->GetY() - 1, 210 - $xs, $this->GetY() - 1);
            $this->couleurTrait([120, 128, 150]);
            foreach ($lignesCv as $i => $lc) {
                $y = $this->GetY();
                $h = $mises[$i][1];
                $this->Rect(15, $y, 180, $h);
                $this->SetFont('Helvetica', 'B', 9);
                $this->couleurTexte(self::MARINE);
                foreach ($mises[$i][0] as $k => $t) {
                    $this->SetXY(17, $y + 1.2 + 4.6 * $k);
                    $this->Cell(131, 4.6, $t, 0, 0, 'L');
                }
                if ($lc[1] !== null) {
                    $this->Line(150, $y, 150, $y + $h);
                    $this->SetTextColor(190, 30, 30);
                    $this->SetXY(150, $y + 1.2);
                    $this->Cell(43, 4.6, pdfMontant($lc[1]), 0, 0, 'R');
                }
                $this->SetY($y + $h);
            }
            $this->Ln(5);
        }

        // Échéancier
        if (!empty($doc['echeances']) && !$conditionsVente) {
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
                $nomsNature = ['FOURNITURE' => 'Fourniture', 'MO' => 'Main d\'œuvre', 'AUTRE' => 'Autres'];
                $this->Cell($cols[1], 7, ' ' . (($e['base_type'] ?? '') !== '' ? $nomsNature[$e['base_type']] . ' - ' : '') . $e['libelle'], 0, 0, 'L');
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
            $this->boite(15, $yb, 88, 'entreprise', ['Date, nom et signature'], 28, false);
            $this->boite(107, $yb, 88, 'accord du client', ['Date, nom et signature'], 28, false);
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
