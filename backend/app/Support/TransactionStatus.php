<?php
namespace App\Support;

/** Display existing request states without conflating queue or appointment status. */
final class TransactionStatus {
 public static function label(?string $status): ?string {
  return match($status) {
   'Pending'=>'Pending',
   'Awaiting Compliance','Awaiting Requirements'=>'Awaiting Requirements',
   'Under Review'=>'Under Review',
   'In Progress'=>'In Progress',
   'Approved'=>'Approved',
   'For Release','Ready for Release'=>'Ready for Release',
   'Released','Completed'=>'Completed',
   'Declined','Disapproved'=>'Disapproved',
   'Cancelled'=>'Cancelled',
   default=>null,
  };
 }
}
