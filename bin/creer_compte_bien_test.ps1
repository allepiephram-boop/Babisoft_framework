$Host.UI.WriteLine('Exigences : 8 caractères minimum, majuscule, minuscule, chiffre et un caractère spécial parmi @$!%*?&.')
$securePassword = Read-Host 'Mot de passe du compte BIEN (saisie masquée)' -AsSecureString
$secureConfirmation = Read-Host 'Confirmer le mot de passe' -AsSecureString
$pointerPassword = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePassword)
$pointerConfirmation = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureConfirmation)
try {
    $password = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointerPassword)
    $confirmation = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointerConfirmation)
    if ($password -ne $confirmation) {
        throw 'Les mots de passe ne correspondent pas.'
    }
    $env:BIEN_TEST_PASSWORD = $password
    & 'C:\xampp\php\php.exe' (Join-Path $PSScriptRoot 'creer_compte_bien_test.php')
    exit $LASTEXITCODE
}
finally {
    Remove-Item Env:\BIEN_TEST_PASSWORD -ErrorAction SilentlyContinue
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointerPassword)
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointerConfirmation)
    $password = $null
    $confirmation = $null
}
