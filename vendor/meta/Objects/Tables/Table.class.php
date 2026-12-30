<?php 

    require('Table.interface.php');
    require('Field/Field.class.php');
    
    class Table implements Tables{
        private $_id;
        private $_name;
        private $_fields = array();
        private $_recordSet = array();
        private $_keys = array();
        private $_current_keys = "";
        public static $_records = array();

        public static $_tableCollection = array();

        private $_rangeSetted = false;

        private $_filter='';
        private $_tenantScoped = false;
        private static $_tenantCode = null;



        
        public function __construct($id, $name){
            $this->_filter = '';
            $this->_id = $id;
            $this->_name = $name;

            //System tables field
            $this->field(2000000,'created_at', FieldType::datetime());
            $this->field(2000001,'modified_at', FieldType::datetime());
            $this->field(2000003,'deleted_at', FieldType::datetime());
            $this->field(9999999,'Id_slug', FieldType::text(128));
            $this->field(2000004,'Id_Incr', FieldType::integer('UNIQUE NOT NULL AUTO_INCREMENT'));

            if(!isset(Table::$_records[$this->_id])){
                Table::$_records[$this->_id] = array();
            }
            if(!isset(Table::$_tableCollection[$name])){
                Table::$_tableCollection[$name] = array();
            }


            Table::$_tableCollection[$name] = $this;

            

        }

        public static function setTenantCode(?string $tenantCode){
            self::$_tenantCode = $tenantCode !== null ? trim($tenantCode) : null;
        }

        public static function getTenantCode(){
            return self::$_tenantCode;
        }

        public function enableTenantScope(){
            if (!isset($this->_fields['Tenant_code'])) {
                Error('La table '.$this->_name.' doit définir Tenant_code pour être isolée par entreprise');
            }
            $this->_tenantScoped = true;
        }

        private function tenantSqlCondition(){
            if (!$this->_tenantScoped) {
                return '';
            }
            if (self::$_tenantCode === null || self::$_tenantCode === '') {
                return ' AND 1=0';
            }
            return ' AND `Tenant_code` = '.db->getConnect()->quote(self::$_tenantCode);
        }
        
        public function field($id, $name, $type, $tableRelation = null, $editable = true, $enabled = true, $onValidate = null, $onLookup = null, $caption = null, $visible=true, $options=null){
            
            if(!isset($this->_fields[$name])){
                $fld = new Field($id, $name, $type, $tableRelation, $editable, $enabled, $onValidate, $onLookup, $caption, $visible, $options);
                $this->_fields[$name] = $fld;
                return $this->_fields[$name];
            }else{
                Error('The field '.$name.' already exists in the table '. $this->_name);
            }
        }

        public function setCurrentKeys(...$keys){
            $this->_current_keys = '';
            foreach ($keys as $key) {
                $this->_current_keys .= $key.',';                
            }
        }
        public function addRecord($record){
            $this->_recordSet[] = $record;
        }
        
        public function getFilters(){
            return $this->_filter;
        }

        public function __get($name){
                switch($name){
                    case 'table_id':
                       return $this->_id;
                        break;
                    case 'table_name':
                        return $this->_name;
                        break;
                    case '_fields':
                        return $this->_fields;
                        break;
                    case 'recordSet':
                        return $this->_recordSet;
                        break;
                    case 'keysList':
                        return $this->_keys;
                        break;
                    case 'keys':
                        $stringKey = '';
                        foreach ($this->_keys as $key) {
                            $stringKey = $stringKey . $key->_value;
                        }
                        return $stringKey;
                        break;
                    default:
                        if(isset($this->_fields[$name])){
                            return $this->_fields[$name];
                        }else{
                            Error("Le champs ".$name." n'existe pas dans la table ".$this->_id." - ".$this->_name);
                        }
                        break;
                }

        }
        
        public function __set($name, $value){
            if(isset($this->_fields[$name])){
                $this->_fields[$name]->_value = $value;
            }else{
                switch($name){
                    case 'id':
                        $this->_id = $value;
                        break;
                    case 'table_name':
                        $this->_name = $value;
                        break;
                    default:
                        if(isset($this->_fields[$name])){
                            $this->_fields[$name] = $value;
                        }else{
                            Error("Le champs ".$name." n'existe pas dans la table ".$this->_id." - ".$this->_name);
                        }
                        break;
                }
            }
        }

        public function unsetRecord($key){
            unset($this->_recordSet[$key]);
            array_values($this->_recordSet);
        }
        /*public function setRecord($key, $rec){
            $this->_recordSet[$key] = $rec;
            array_values($this->_recordSet);
        }*/
        
        public function Validate($field, $value=null){
                if(isset($this->_fields[$field])) {
                    if($value != null) {
                        $this->_fields[$field]->_value = $value;
                        $this->_fields[$field]->onValidate();
                    }else{                        
                        $this->_fields[$field]->onValidate();
                    }
                    
                    return true;
                }else{
                    Error('Erreur de Validation. Champs \''.$field.'\' inconnu dans la table \''. $this->_name.'\'');
                }
            
        }
        
        public function get(...$keys){
            $this->loadTable();
            if(count($keys) == count($this->_keys)){
                $stringKey = '';
                foreach($keys as $key){
                    $stringKey = $stringKey.$key;
                }
                if(isset(Table::$_records[$this->_id][$stringKey])) {
                    $this->copyRecord(Table::$_records[$this->_id][$stringKey]);
                    array_push($this->_recordSet, $this);
                    return Table::$_records[$this->_id][$stringKey];
                }else
                    return false;
            }else{
                Error('Nombre de clé(s) incorrect. Vous devirez avoir \''. count($this->_keys).'\' clé(s) pour la table \''. $this->_name.'\'');
            }
        }


        public function setFilter($field,$pattern,...$values){
            if(isset($this->_fields[$field])) {
                $s = $pattern;

                for ($i = 0; $i < count($values); $i++) {
                    $s = preg_replace('[%[' . ($i + 1) . ']]', " '" . $values[$i] . "' ", $s);
                }
                $s = str_replace("|", " OR " . $this->_fields[$field]->_name . " ", $s);
                $s = str_replace("&", " AND " . $this->_fields[$field]->_name . " ", $s);
                return $this->_filter .= ' AND (' . ($this->_fields[$field]->_name . " " . $s) . ')';
            }else{
                Error('Le champ '.$field.' n\'existe pas dans la table '.$this->_id.' - '.$this->_name);
            }
        }

/*
        public function setRange($field, $value){
            if(!$this->_rangeSetted) {
                $this->loadTable();
                $records = Table::$_records[$this->_id];
                $this->_recordSet = array();

                foreach ($records as $record) {
                    if ($record->_fields[$field]->_value == $value) {
                        array_push($this->_recordSet, $record);
                    }
                }
                $this->_rangeSetted = true;
            }
            if(!empty($this->_recordSet)) {
                $records = $this->_recordSet;
                $this->_recordSet = array();
                foreach ($records as $record) {
                    if ($record->_fields[$field]->_value == $value)
                        array_push($this->_recordSet, $record);
                }
            }
        }*/

        

        public function setRange($field, $value, $endValue='')
        {
            if(isset($this->_fields[$field])) {
                if($endValue != '')
                    $this->setFilter($field, ">=%1&<=%2", $value, $endValue);
                else
                    $this->setFilter($field, "=%1", $value);
            }
        }

        public function Find(){
            if($this->_filter == '')
                Error('Aucun filtre n\'est définit. Vous ne pouvez pas utiliser la foncition Find(). Utilisez plustôt la fonction FindAll().');
             else {
                return $this->FindAll();
             }
         }

        public function Exists(){
            $this->loadTable();

            $stringKey = '';
            if(!empty($this->_keys)) {

                $this->testKeys();

                foreach ($this->_keys as $key) {
                    $stringKey = $stringKey . $key->_value;
                }
                return isset(Table::$_records[$this->_id][$stringKey]) ? true : false;
            }else
                return false;

        }
        /*
        public function FindSet(){
            if(!empty($this->_recordSet)) {
                return $this->_recordSet;
            }
            else return false;
        }
        */
        
        public function FindSet(){
            $this->FindAll();
            if(!empty($this->_recordSet)) {
                return $this->_recordSet;
            }
            else return false;
        }

        public function FindFirst(){  
            $this->FindAll();          
            if(!empty($this->_recordSet)) {
                $this->copyRecord_internal(reset($this->_recordSet));
                array_push($this->_recordSet, $this);
                return true;
            } else
                return false;
        }
        
        public function FindLast(){            
            $this->FindAll();
            if(!empty($this->_recordSet)){
                $this->copyRecord(end($this->_recordSet));
                array_push($this->_recordSet, $this);
                return true;
            } else
                return false ;
        }

        public function FindAll()
        {
            $this->loadTable();
            if(!empty(Table::$_records[$this->_id])) {
                $this->_recordSet = Table::$_records[$this->_id];
                return true;
            }
            else
                return false;
        }

        Public function Count(){
            if($this->FindAll())
                return count($this->_recordSet);
            else
                return 0;
        }
        
        public function Insert($trigger=true){
            if ($this->_tenantScoped) {
                if (self::$_tenantCode !== null && self::$_tenantCode !== '') {
                    $this->_fields['Tenant_code']->_value = self::$_tenantCode;
                }
                if (IsNullOrEmptyString($this->_fields['Tenant_code']->_value)) {
                    Error('Tenant obligatoire pour créer un enregistrement dans '.$this->_name);
                }
            }
            $this->loadTable();
            $stringKey = '';
            $slug = md5(uniqid(rand(), true));
            if(!empty($this->_keys)){
                /*$this->testKeys();*/

                foreach($this->_keys as $key){
                    $stringKey = $stringKey.$key->_value;
                    $slug = $slug.$key->_value;
                }

                if($trigger == true){
                    $this->onInsert();
                }

                if(!isset(Table::$_records[$this->_id][$stringKey])){
                    if(IsNullOrEmptyString($this->created_at->value))
                        $this->Validate("created_at",date('Y-m-d H:i:s'));

                    //if(IsNullOrEmptyString($this->modified_at->value))
                        $this->Validate("modified_at",date('Y-m-d H:i:s'));

                    if(IsNullOrEmptyString($this->Id_slug->value))
                        $this->Validate("Id_slug",value: $slug);
                    
                    Table::$_records[$this->_id][$stringKey] = $this;
                   
                    
                    db->executeQuery($this->MySQL_InsertQuery());

                    if(db->getError()[1] != 0)
                       Error("Erreur Code: ". db->getError()[1]." message ". db->getError()[2]);
                    else {
                        
                        //$this->setRecord($stringKey, $this);
                        return array("status" => 201, "message" => "Created", "result" => json_decode($this));
                    }
                }else{
                    Error("message: Duplicata pour la clé primaire '".$stringKey."' dans la table '". $this->_name."'");
                }
            }else{
                Error("message: ".' Vous devriez définir au moins une clé');
            }
        }

        public function Keys(...$names){

            foreach ($names as $name){
                array_push($this->_keys, $this->_fields[$name]);
            }
        }
        
        public function Modify($trigger=true)
        {
            if ($this->_tenantScoped) {
                if (self::$_tenantCode === null || self::$_tenantCode === '') {
                    Error('Tenant requis pour modifier un enregistrement dans '.$this->_name);
                }
                $this->_fields['Tenant_code']->_value = self::$_tenantCode;
            }
            $stringKey = '';            
            $slug = md5(uniqid(rand(), true));
            if (!empty($this->_keys)) {
                /*$this->testKeys();*/
                foreach ($this->_keys as $key) {
                   $stringKey = $stringKey . $key->_value;
                }
                /*if (isset(Table::$_records[$this->_id][$stringKey])) {*/

                    if ($trigger == true) {
                        $this->onModify();
                    }

                    $this->Validate("modified_at", date('Y-m-d H:i:s'));
                    if(IsNullOrEmptyString($this->Id_slug->value))
                        $this->Validate("Id_slug",value: $slug);
                    

                    //Table::$_records[$this->_id][$stringKey] = $this;
                    db->executeQuery($this->MySQL_UpdateQuery());
                    //Error($this->MySQL_UpdateQuery());
                    if(db->getError()[1] != 0)
                        Error("Erreur SQL N°: ".db->getError()[1]."<br>message: ".db->getError()[2]);
                    
                    //$this->setRecord($stringKey, $this);
                    //$this->refresh();
                return array("status" => 200, "message" => "Modified", "result" => json_decode($this));
                /*} else {
                    return false;
                }*/
            } else {
                return false;
            }
        }

        public function Delete($trigger=true){
            $stringKey = '';
            if(!empty($this->_keys)) {
                /*$this->testKeys();*/
                foreach ($this->_keys as $key) {
                    $stringKey = $stringKey . $key->_value;
                }
                if($trigger == true){
                    $this->onDelete();
                }
                //if(isset(Table::$_records[$this->_id][$stringKey])) {
                    db->executeQuery($this->MySQL_DeleteQuery());                          
                    
                    if(db->getError()[1] != 0)
                        Error("Erreur SQL N°: ".db->getError()[1]."<br>message: ".db->getError()[2]);
                    else{
                        foreach($this->recordSet as $k => $r){
                            if($r->keys == $this->keys)
                                $this->unsetRecord($k);
                        }
                        return true;
                    }
                /*}else{
                    return false;
                }*/
            }else
                return false;
        }
        
        public function onInsert(){}
        
        public function onDelete(){}
        
        public function onModify(){}
        
        public function onRename(){}

        public function testField($field, $testvalue=null)
        {
            if(isset($this->_fields[$field])){
                $field = $this->_fields[$field];
                if ($testvalue == null) {
                    if ($field == null)
                        Error('Le champ est null');
                    if ($field->_value == null || $field->_value == '')
                        Error("Le Champ '" . $field->_name . "' doit avoir une valeur dans l'enregistrement '" . $this->_name . "' clé '" . $this->keys . "'");
                }else{
                    if ($field->_value != $testvalue)
                        Error("La valeur du Champ '" . $field->_name . "' doit être '" . $testvalue . "' mais la valeur actuelle est '".$field->_value."'. clé '" . $this->keys . "'");
                }
            }else{
                Error('Le champ '.$field.' n\'existe pas');
            }
        }

        public function copyRecord($record)
        {
            $this->reset();
            foreach ($record->_fields as $key => $value) {
                if(isset($this->_fields[$key])){
                    $this->{$key}->_value =  $value->value;
                }else{
                    Error("Le champ ".$key." n'existe pas dans la table ". $this->_name);
                }
                $this->Id_slug->_value = '';
                $this->Id_Incr->_value = '';
            }
            $this->_recordSet = $record->_recordSet;
        }
        public function copyRecord_internal($record)
        {
            $this->reset();
            foreach ($record->_fields as $key => $value) {
                if(isset($this->_fields[$key])){
                    $this->{$key}->_value =  $value->value;
                }else{
                    Error("Le champ ".$key." n'existe pas dans la table ". $this->_name);
                }
                
                $slug = md5(uniqid(rand(), true));
                //$this->Id_slug->_value = $slug  ;
                //$this->Id_Incr->_value = '';
            }
            $this->_recordSet = $record->_recordSet;
        }
        public function clearFields()
        {
            $n = new ($this::class);
            $this->_fields = $n->_fields;
        }
        public function getRecordByJson($record)
        {   
            if(is_array($record)){
                foreach ($record as $rec) {    
                    $n = new ($this::class);                
                    foreach ($rec as $key => $value) {
                        $n->{$key} = $value;
                        $this->{$key} =  $value;
                    }
                    array_push($this->_recordSet, $n);
                }
            }else{  
                     
                    $n = new ($this::class);                
                    foreach ($record as $key => $value) {
                        $n->{$key} =  $value;
                        $this->{$key} = $value;
                    }
                    array_push($this->_recordSet, $n);
                    
                }
        }

        public function InsertRec($n){
            array_unshift($this->_recordSet, $n);
        }

        private function testKeys(){
            foreach ($this->_keys as $key) {
                $this->testField($key);
            }
        }

        public function AllKeysGiven(){
            $allGiven = true;
            foreach ($this->_keys as $key) {
                if($key->_value == null || $key->_value == '')
                    return false;
            }
            return $allGiven;
        }

        public function MySQL_CreateQuery(){
            if(count($this->_keys)<=0)
                Error("Vous devez définir au moins une clé primaire pour la table '".$this->_name."'");
            $query = 'CREATE TABLE IF NOT EXISTS `'.$this->_name.'` ( ';
            foreach ($this->_fields as $field) {
                $query .= '`'.$field->_name.'` '.$field->_type.',';
            }
            $query .= 'PRIMARY KEY(`Id_slug`), UNIQUE(';
            if ($this->_tenantScoped) {
                $query .= '`Tenant_code`,';
            }
            foreach ($this->_keys as $key) {
                $query .= '`'.$key->_name.'`,';
            }
            $query = substr($query, 0,strlen($query)-1). ')
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8; ALTER TABLE `'.$this->_name.'` AUTO_INCREMENT=1;'."\n";

            return $query;
        }

        public function MySQL_UpdateSchema(){
            $existantes = [];
            foreach (db->getResult('SHOW COLUMNS FROM `'.$this->_name.'`') ?: [] as $colonne) {
                $existantes[$colonne['Field']] = true;
            }
            $columns = [];
            foreach ($this->_fields as $field) {
                if (!isset($existantes[$field->_name]))
                    $columns[] = 'ADD COLUMN `'.$field->_name.'` '.$field->_type;
            }
            if (!$columns) {
                return '';
            }
            return 'ALTER TABLE `'.$this->_name.'` '.implode(', ', $columns).';'."\n";
        }

        // Valeur SQL d'un champ. Le mode SQL strict refuse '' dans une date ou un nombre :
        // une date vide devient NULL, un nombre vide devient 0 (ce que faisait MySQL sans mode strict).
        private function sqlValeur($field){
            $v = $field->_value;
            $type = strtoupper(ltrim((string) $field->_type));
            $estDate = strpos($type, 'DATE') === 0 || strpos($type, 'TIME') === 0;
            // Les anciennes lignes portent une date « 0000-00-00 », refusée par le mode strict
            if ($estDate && is_string($v) && strpos($v, '0000-00-00') === 0) {
                return 'NULL';
            }
            if ($v === null || $v === '' || $v === false) {
                if ($estDate) {
                    return 'NULL';
                }
                if (strpos($type, 'INT') === 0 || strpos($type, 'DECIMAL') === 0 || strpos($type, 'BOOLEAN') === 0) {
                    return '0';
                }
            }
            return '"'.$v.'"';
        }

        public function MySQL_InsertQuery(){
            $query = 'INSERT INTO `'.$this->_name.'`( ';
            foreach ($this->_fields as $field) {
                $query .=  '`'.$field->_name.'`,';
            }
            $query = substr($query, 0,strlen($query)-1);
            $query .=') VALUES ( ';
            foreach ($this->_fields as $field) {
                if($this->checkTableRelation($field, $field->_value))
                    $query .= $this->sqlValeur($field).',';
            }
            $query = substr($query, 0,strlen($query)-1). '
            )';
            
            return $query;
        }

        public function MySQL_SelectQuery($details=""){
            $query = 'SELECT * FROM `'.$this->_name.'` WHERE (`deleted_at` IS NULL OR `deleted_at` = "0000-00-00 00:00:00") '.$this->_filter.$this->tenantSqlCondition().' ORDER BY '.$this->_current_keys.'`Id_Incr` ASC '.$details;

            return $query;
        }

        public function MySQL_DeleteQuery(){
            //$query = 'UPDATE `'.$this->_name.'` SET `deleted_at` = "'.date('Y-m-d H:i:s').'" WHERE ';
            $query = 'DELETE FROM `'.$this->_name.'` WHERE ';
            foreach ($this->_keys as $key) {
                $query .= $key->_name.'="'.$key->_value.'" AND ';
            }
            $query = substr($query, 0,strlen($query)-4).$this->tenantSqlCondition().';';

            return $query;
        }

        public function MySQL_UpdateQuery(){
            $query = 'UPDATE `'.$this->_name.'` SET ';
            foreach ($this->_fields as $field) {
                if($field->_name != 'Id_Incr' && $field->_name != 'Id_slug' && $field->_name != 'created_at') {
                    //if($field->_value != null) {
                        //if($field->_value != '') {
                        if($this->checkTableRelation($field, $field->_value))
                            $query .= $field->_name . '=' . $this->sqlValeur($field) . ',';
                        //}
                    //}
                }
            }
            $query = substr($query, 0,strlen($query)-1). '
            WHERE ';


            foreach ($this->_keys as $key) {
                $query .= $key->_name.'="'.$key->_value.'" AND ';
            }
            $query = substr($query, 0,strlen($query)-4).$this->tenantSqlCondition().';';

            return $query;
        }
        
        //public function OnAfterGetRecord(Table &$record){}

        public function loadTable(){
            Table::$_records[$this->_id] = array();
            $this->_recordSet = array();

            $data = db;
            $datas = $data->getResultAssoc($this->MySQL_SelectQuery());
            if($data->getError()[1] != 0)
                Error("Erreur SQL N°: ".$data->getError()[1]."<br>message: ".$data->getError()[2]);
            else if(!empty($datas)){
                $record = Table::$_tableCollection[$this->_name];
                foreach ($datas as $key => $value) {
                    $record = $record->reset();
                    foreach ($value as $key2 => $value2) {
                        $record->{$key2} = $value2 ;                           
                    }
                    //$this->OnAfterGetRecord($record);
                    Table::$_records[$this->_id][$record->keys] = $record;
                }

            }else{
                Table::$_records[$this->_id] = array();
                $this->_recordSet = array();
            }
        }

        public function reset(){
            return new ($this::Class);
        }

        public function __toString(){
            if(Count($this->_recordSet) <= 0)
                array_push($this->_recordSet, $this);

            // json_encode échappe les retours à la ligne, tabulations et guillemets
            $lignes = [];
            foreach ($this->_recordSet as $record) {
                $ligne = [];
                foreach ($record->_fields as $field) {
                    $ligne[$field->_name] = (string) $field->_value;
                }
                $lignes[] = $ligne;
            }

            return json_encode($lignes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        private function checkTableRelation($field, $value){
            if($field->tableRelation != null){
                if($value !== null && $value !== ''){
                    $relationTable = $field->tableRelation;
                    $relationTable->setRange($relationTable->keysList[0]->_name, $value);
                    if($relationTable->FindFirst()){
                        return true;
                    }else{
                        Error("Contrainte de clé étrangère pour le champs '".$field->_name."'. La valeur '".$value."' n'existe pas, dans la table associée '".$relationTable->table_name."'. Record: ".$this->keys);
                    }
                }else{
                    return true;
                }            
            }else{
                return true;
            }
        }

        public function preInsert($rec=null, $trigger=false){
            $stringKey = '';
            $slug = md5(uniqid(rand(), true));

            if($rec == null){
                foreach($this->_keys as $key){
                    $stringKey = $stringKey.$key->_value;
                    $slug = $slug.$key->_value;
                }

                if($trigger == true){
                    $this->onInsert();
                }

                if(!isset(Table::$_records[$this->_id][$stringKey])){
                    if(IsNullOrEmptyString($this->created_at->value))
                        $this->Validate("created_at",date('Y-m-d H:i:s'));

                    //if(IsNullOrEmptyString($this->modified_at->value))
                        $this->Validate("modified_at",date('Y-m-d H:i:s'));

                    if(IsNullOrEmptyString($this->Id_slug->value))
                        $this->Validate("Id_slug",$slug);

                    if(IsNullOrEmptyString($this->Id_Incr->value))
                        $this->Validate("Id_Incr","");

                    //Table::$_records[$this->_id][$stringKey] = $this;
                    $nw = $this;
                    array_push($this->_recordSet, $nw);
                    
                }else{
                    Error("message: Duplicata pour la clé primaire '".$stringKey."' dans la table '". $this->_name."'");
                }
            }else{
                foreach($rec->_keys as $key){
                $stringKey = $stringKey.$key->_value;
                $slug = $slug.$key->_value;
                }

                if($trigger == true){
                    $rec->onInsert();
                }

                if(!isset(Table::$_records[$rec->_id][$stringKey])){
                    if(IsNullOrEmptyString($rec->created_at->value))
                        $rec->Validate("created_at",date('Y-m-d H:i:s'));

                    //if(IsNullOrEmptyString($rec->modified_at->value))
                        $rec->Validate("modified_at",date('Y-m-d H:i:s'));

                    if(IsNullOrEmptyString($rec->Id_slug->value))
                        $rec->Validate("Id_slug",$slug);

                    if(IsNullOrEmptyString($rec->Id_Incr->value))
                        $rec->Validate("Id_Incr","");

                    //Table::$_records[$rec->_id][$stringKey] = $rec;                    
                    array_push($this->_recordSet, $rec);

                }else{
                    Error("message: Duplicata pour la clé primaire '".$stringKey."' dans la table '". $rec->_name."'");
                }                
            }
        }

        public function refresh(){           
            foreach($this->_keys as $key){
                $this->setFilter($key->_name,'=%1', $key->value);                
            }
            $this->FindFirst();
        }
        

        public function Init(){
            $new = new $this;
            $this->copyRecord($new);
            $this->_recordSet = $new->_recordSet;
            return $new;
            //array_push($this->_recordSet,$new);
        }
    }
    
    
    
?>