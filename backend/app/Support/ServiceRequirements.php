<?php
namespace App\Support;

class ServiceRequirements {
 public static function forVisit(array $service, string $type): array {
  $field = $type === 'appointment' ? 'appointmentRequirements' : 'walkinRequirements';
  return $service[$field] ?? $service['requirements'] ?? [];
 }
}
