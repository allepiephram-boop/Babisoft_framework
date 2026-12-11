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

        $this->Keys('numero_facture', 'no_ligne');
    }
      public function onInsert() {}
     public function onModify() {}
    public function onDelete() {}
}
?>