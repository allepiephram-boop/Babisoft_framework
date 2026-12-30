<?php
// Historique des paiements. Une échéance se paie en une seule fois :
// la clé (numero_devis, no_echeance) interdit un second enregistrement.
class Paiement extends Table {
    public function __construct()
    {
        parent::__construct(50008, 'paiement');

        $this->field(1, 'numero_devis', FieldType::text(20), caption:'Numero devis');
        $this->field(2, 'no_echeance', FieldType::integer(), caption:'Numero échéance');
        $this->field(3, 'numero_facture', FieldType::text(20), caption:'Numero facture');
        $this->field(4, 'date_paiement', FieldType::date(), caption:'Date du paiement');
        $this->field(5, 'montant', FieldType::integer(), caption:'Montant');
        $this->field(6, 'moyen', FieldType::text(20), caption:'Moyen');
        $this->field(7, 'reference', FieldType::text(60), caption:'Référence');
        $this->field(8, 'saisi_par', FieldType::text(100), caption:'Saisi par');
        $this->field(9, 'Tenant_code', FieldType::text(50), caption:'Entreprise');
        $this->enableTenantScope();

        $this->Keys('numero_devis', 'no_echeance');
    }
    public function onInsert() {}
    public function onModify() {}
    public function onDelete() {}
}
