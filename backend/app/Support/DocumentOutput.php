<?php
namespace App\Support;
use Illuminate\Support\Facades\{DB,Schema};

/**
 * Service-level document output, confirmed by the office in the Super Admin service settings.
 * Stored as service_catalog payload arta.documentOutput (an operational setting, not an ARTA
 * service standard). Captured at intake as documentOutputSnapshot so later catalog edits never
 * change transactions already in progress. Missing or unknown values mean "not_confirmed",
 * which keeps the behaviour that existed before this setting.
 */
final class DocumentOutput {
 public const VALUES=['not_confirmed','none','physical','digital','both'];

 public static function normalize(mixed $value): string {
  return in_array($value,self::VALUES,true)?$value:'not_confirmed';
 }
 public static function forService(?string $key): string {
  if(!$key||!Schema::hasTable('service_catalog'))return 'not_confirmed';
  $payload=json_decode(DB::table('service_catalog')->where('key',$key)->value('payload')??'{}',true);
  return self::normalize(is_array($payload)?($payload['arta']['documentOutput']??null):null);
 }
 /** The value captured for a queue, appointment or transaction record. */
 public static function of(array $record): string {
  return self::normalize($record['documentOutputSnapshot']??null);
 }
 public static function allowsPreparation(string $output): bool { return $output!=='none'; }
 public static function allowsPhysical(string $output): bool { return in_array($output,['not_confirmed','physical','both'],true); }
 public static function allowsDigital(string $output): bool { return in_array($output,['not_confirmed','digital','both'],true); }
}
