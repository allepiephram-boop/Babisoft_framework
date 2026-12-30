<?php
class Facture extends Table {
    public function __construct()
    {
        parent::__construct(50006, 'facture');

        $this->field(1, 'numero', FieldType::text(20), caption:'Numero facture');
         $this->field(2, 'date_facture', FieldType::date(), caption:'Date de la facture');
          $this->field(3, 'date_echeance', FieldType::date(), caption:'Date d\'échéance');
           $this->field(4, 'code_client', FieldType::text(20), tableRelation: new Client(), caption:'Client');
            $this->field(5, 'numero_devis', FieldType::text(20), tableRelation: new Devis(), caption:'Devis d\'origine');
             $this->field(6, 'statut', FieldType::text(20), caption:'Statut');
              $this->field(7, 'total_ht', FieldType::integer(), caption:'Total HT');
               $this->field(8, 'montant_tva', FieldType::integer(), caption:'TVA');
                $this->field(9, 'total_ttc', FieldType::integer(), caption:'Total TTC');
        $this->field(10, 'taux_tva', FieldType::integer(), caption:'Taux TVA');
        $this->field(11, 'remise_pourcentage', FieldType::integer(), caption:'Remise (%)');
        $this->field(12, 'montant_remise', FieldType::integer(), caption:'Montant remise');

         $this->field(13, 'recap_detail', FieldType::integer(), caption:'Détailler le récapitulatif');
          $this->field(14, 'Tenant_code', FieldType::text(50), caption:'Entreprise');
          $this->enableTenantScope();
       $this->Keys('numero');
    }
      public function onInsert() {}
     public function onModify() {}
    public function onDelete() {}
}
?>