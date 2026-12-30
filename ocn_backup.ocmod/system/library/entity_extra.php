<?php
declare(strict_types=1);
namespace OcnBackup;

trait EntityExtra {
    // New entity types never import arbitrary extension columns.
    private function importColumns(string $table): string {
        if (!in_array($this->type,['manufacturer','information','customer'],true)) return '*';
        return match ($table) {
            'customer'=>'customer_id,customer_group_id,store_id,language_id,firstname,lastname,email,telephone,date_added',
            'address'=>'address_id,customer_id,firstname,lastname,company,address_1,address_2,city,postcode,country_id,zone_id,`default`',
            'manufacturer'=>'manufacturer_id,name,image,sort_order',
            'information'=>'information_id,sort_order,status',
            'information_description'=>'information_id,language_id,title,description,meta_title,meta_description,meta_keyword',
            'manufacturer_to_store','information_to_store'=>$this->type.'_id,store_id',
            'manufacturer_to_layout','information_to_layout'=>$this->type.'_id,store_id,layout_id',
            'seo_url'=>'seo_url_id,store_id,language_id,`key`,`value`,keyword,sort_order'
        };
    }

    private function protectRows(string $name, array $rows): array {
        foreach ($rows as &$row) {
            if ($name==='customer') {
                $row += ['password'=>'','custom_field'=>'{}','newsletter'=>0,'ip'=>'','status'=>0,
                    'safe'=>0,'commenter'=>0,'token'=>'','code'=>''];
            } elseif ($name==='address') {
                $row['custom_field']='{}';
            } elseif ($name==='information') {
                $row['status']=0;
            }
        }
        return $rows;
    }

    private function extraLinks(): void {
        if ($this->type==='customer' && isset($this->rows['customer'][0])) {
            $profile=$this->rows['customer'][0];
            $email=$profile['email'];
            if (!filter_var($email,FILTER_VALIDATE_EMAIL) || !$profile['customer_group_id'] ||
                $this->query('SELECT 1 FROM '.$this->table($this->target,'customer').' WHERE LOWER(TRIM(email))=LOWER(?) LIMIT 1',[$email])) {
                $this->blockers[]='customer_identity';
            }
            foreach (['customer_token','customer_authorize','customer_approval','customer_affiliate','customer_reward',
                'customer_transaction','subscription','cart','customer_wishlist'] as $name) {
                if ($this->query('SELECT 1 FROM '.$this->table($this->target,$name).' WHERE customer_id=? LIMIT 1',[$this->id])) {
                    $this->blockers[]='customer_links';
                }
            }
            // Existing orders may belong to a different owner of this numeric ID.
            $orders=$this->table($this->target,'order');
            $original=$this->table($this->source,'order');
            if ($this->query("SELECT 1 FROM $orders o WHERE o.customer_id=? AND NOT EXISTS
                (SELECT 1 FROM $original b WHERE b.order_id=o.order_id AND b.customer_id=o.customer_id
                AND b.store_id=o.store_id AND b.email=o.email AND b.email=?) LIMIT 1",[$this->id,$email])) {
                $this->blockers[]='customer_orders';
            }
            $defaults=0;
            foreach ($this->rows['address'] as $row) {
                $defaults+=(int)$row['default'];
                if (!$row['country_id']) $this->blockers[]='country';
                if ($row['zone_id']) {
                    $zone=$this->reference('zone',(int)$row['zone_id']);
                    if (!$zone || $zone['country_id']!==$row['country_id']) $this->blockers[]='zone';
                }
            }
            if ($defaults>1) $this->blockers[]='address';
        }
        if ($this->type==='manufacturer') {
            $products=$this->table($this->target,'product');
            $original=$this->table($this->source,'product');
            if ($this->query("SELECT 1 FROM $products p WHERE p.manufacturer_id=? AND NOT EXISTS
                (SELECT 1 FROM $original s WHERE s.product_id=p.product_id AND s.manufacturer_id=p.manufacturer_id) LIMIT 1",[$this->id])) {
                $this->blockers[]='manufacturer_products';
            }
        }
        if (in_array($this->type,['manufacturer','information'],true)) {
            $stores=array_column($this->rows[$this->type.'_to_store'],'store_id');
            foreach (array_merge($this->rows[$this->type.'_to_layout'],$this->rows['seo_url']) as $row) {
                if (!in_array($row['store_id'],$stores,true)) $this->blockers[]='store_link';
            }
        }
    }

    private function setting(string $key, ?string $digest, string $confirmation): array {
        $store=$this->id-1;
        $plan=['source'=>$this->source,'target'=>$this->target,'type'=>'setting','id'=>$this->id,
            'tables'=>[$this->prefix.'setting'=>1],'files'=>[],'store'=>$store];
        $deny=static fn(string $reason)=>$plan+['state'=>'blocked','blockers'=>[$reason],'digest'=>null];
        $pattern=match ($key) {
            'config_pagination','config_pagination_admin'=>'/^(?:[1-9][0-9]?|100)$/D',
            'config_product_count','config_stock_display','config_stock_warning','config_review_status'=>'/^[01]$/D',
            default=>null
        };
        if (!$pattern) return $deny('setting_forbidden');
        $this->inspect('setting');
        if ($store) $this->reference('store',$store);
        if ($this->blockers) return $deny('dependency:store');
        foreach ([$this->source,$this->target] as $db) {
            $table=$this->table($db,'setting');
            $rows=$this->query("SELECT setting_id,code,`key`,`value`,serialized FROM $table WHERE store_id=? AND `key`=? LIMIT 2",[$store,$key]);
            $row=$rows[0]??null;
            if (count($rows)>1 || ($row && ($row['code']!=='config' || $row['key']!==$key ||
                (int)$row['serialized']!==0 || !preg_match($pattern,(string)$row['value'])))) return $deny('setting_invalid');
            $values[]=$row;
        }
        [$source,$target]=$values;
        if (!$source) return $deny('missing_entity');
        if ($source['value']===($target['value']??null)) return $deny('setting_same');
        $right=$target?'update':'insert';
        foreach ($this->db->query('SHOW FULL COLUMNS FROM '.$table) as $column) {
            if (($target ? $column['Field']==='value' : $column['Field']!=='setting_id')
                && !in_array($right,explode(',',$column['Privileges']),true)) return $deny('permission:setting');
        }
        $plan['setting']=['key'=>$key,'current'=>$target['value']??null,'backup'=>$source['value']];
        $hash=hash('sha256',serialize([$plan,$values,$this->references,$this->schema]));
        if ($digest!==null) {
            if ($confirmation!=='TESTED_BACKED_UP_OFFLINE' || !hash_equals($hash,$digest)) return $deny('changed');
            $before=$this->storeDigest();
            $stmt=$this->db->prepare($target ? "UPDATE $table SET `value`=? WHERE setting_id=?" :
                "INSERT INTO $table (store_id,code,`key`,`value`,serialized) VALUES (?,'config',?,?,0)");
            $stmt->execute($target ? [$source['value'],$target['setting_id']] : [$store,$key,$source['value']]);
            if ($stmt->affected_rows!==1 || $this->db->warning_count) throw new \RuntimeException('setting');
            $id=$target['setting_id']??$stmt->insert_id;
            $plan['receipt']=['before'=>$before,'after'=>$this->storeDigest(),'setting'=>[$id,$target['value']??null]];
            $this->commitEntity($plan['receipt'],false);
        }
        return $plan+['digest'=>$hash,'state'=>$digest===null?'ready':'applied','blockers'=>[]];
    }

    private function undoSetting(array $receipt): array {
        if (!hash_equals($receipt['after'],$this->storeDigest())) throw new \RuntimeException('changed');
        [$id,$value]=$receipt['setting'];
        $table=$this->table($this->target,'setting');
        $stmt=$this->db->prepare($value===null ? "DELETE FROM $table WHERE setting_id=?" :
            "UPDATE $table SET `value`=? WHERE setting_id=?");
        $stmt->execute($value===null ? [$id] : [$value,$id]);
        if ($stmt->affected_rows!==1 || $this->db->warning_count ||
            !hash_equals($receipt['before'],$this->storeDigest())) throw new \RuntimeException('different');
        $this->commitEntity($receipt,true);
        return ['state'=>'undone','checkpoint'=>$receipt['checkpoint']];
    }
}
