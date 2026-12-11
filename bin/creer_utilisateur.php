<?php
// Crée un compte employé, ou change son mot de passe, ou le désactive.
//   php bin/creer_utilisateur.php email@bien.ci "Prénom Nom"
//   php bin/creer_utilisateur.php email@bien.ci --desactiver
require __DIR__ . '/amorce.php';

$email = strtolower(trim($argv[1] ?? ''));
$nom   = trim($argv[2] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/["\\\\]/', $email . $nom) || $nom === '') {
    exit("Usage : php bin/creer_utilisateur.php email \"Prénom Nom\"  (ou email --desactiver)\n");
}

$user = new User();
$existe = (bool) $user->get($email);

if ($nom === '--desactiver') {
    if (!$existe) {
        exit("Compte introuvable.\n");
    }
    $user->Validate('Is_active', '0');
    $user->Modify();
    db->commit();
    exit("Compte désactivé.\n");
}

echo "Mot de passe (8 caractères minimum, visible à la saisie) : ";
$motDePasse = rtrim((string) fgets(STDIN), "\r\n");
if (strlen($motDePasse) < 8) {
    exit("Mot de passe trop court.\n");
}

if (!$existe) {
    $user = new User();
    $user->Validate('Email', $email);
}
$user->Validate('Full_name', $nom);
$user->Validate('Password', Security::hashPassword($motDePasse));
$user->Validate('Is_active', '1');
$existe ? $user->Modify() : $user->Insert();
db->commit();
echo $existe ? "Compte mis à jour.\n" : "Compte créé.\n";
