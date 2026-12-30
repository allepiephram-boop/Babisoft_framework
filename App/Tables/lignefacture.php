<?php
class LigneFacture extends Table {
    public function __construct()
    {
        parent::__construct(50007, 'ligne_facture');

        $this->field(1, 'numero_facture', FieldType::text(20), tableRelation: new Facture(), caption:'Numero facture');
         $this->field(2, 'no_ligne', FieldType::integer(), caption:'Numero ligne');
          $this->field(3, 'code_produit', FieldType::text(20), tableRelation: new Produit(), caption:'Produit');
           $this->field(4, 'designation', FieldType::text(150), caption:'Désignation');
            $this->field(5, 'quantite', FieldType::decimal('(10,2)'), caption:'Quantité');
             $this->field(6, 'prix_unitaire', FieldType::integer(), caption:'Prix unitaire');
              $this->field(7, 'total_ligne', FieldType::integer(), caption:'Total ligne');
        $this->field(8, 'categorie', FieldType::text(100), caption:'Catégorie');

         $this->field(9, 'section_no', FieldType::integer(), caption:'Numero de catégorie');
        $this->field(10, 'section_titre', FieldType::text(100), caption:'Titre de la catégorie');
        $this->field(11, 'section_libelle', FieldType::text(60), caption:'Libellé du total de la catégorie');
        $this->field(12, 'section_note', FieldType::text(250), caption:'Note de la catégorie');
        $this->field(13, 'section_continue', FieldType::integer(), caption:'Continuer la numérotation');
        $this->field(14, 'bloc_no', FieldType::integer(), caption:'Numero de désignation');
        $this->field(15, 'unite', FieldType::text(10), caption:'Unité');
        $this->field(16, 'type_ligne', FieldType::text(10), caption:'Type de ligne');
         $this->field(17, 'section_type', FieldType::text(10), caption:'Nature de la catégorie');
        $this->field(18, 'Tenant_code', FieldType::text(50), caption:'Entreprise');
        $this->enableTenantScope();
      $this->Keys('numero_facture', 'no_ligne');
    }
      public function onInsert() {}
     public function onModify() {}
    public function onDelete() {}
}
?>