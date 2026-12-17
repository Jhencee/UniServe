<?php
namespace App\Support;
class ServicePrivacy {
 const DEFAULTS=['incident_report','concern','scholarship_txn','excuse_letter'];
 public static function confidential(?string $key):bool {
  $data=ServiceCatalog::instance()->payload($key);if($data!==null&&array_key_exists('confidential',$data))return (bool)$data['confidential'];
  return in_array($key,self::DEFAULTS,true);
 }
}
