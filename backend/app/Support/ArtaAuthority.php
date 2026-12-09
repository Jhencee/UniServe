<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

class ArtaAuthority
{
    public static function supervisorApproval(object $decisionMaker, array $input): array
    {
        $supervisor = DB::table('staff_users')->where('id', $input['supervisorId'] ?? '')
            ->where('is_active', true)->first();
        abort_unless($supervisor && $supervisor->id !== $decisionMaker->id
            && (bool)($supervisor->arta_immediate_supervisor ?? false), 422,
            'Select an active immediate supervisor with a recorded authority designation.');
        abort_unless(mb_strlen(trim($supervisor->arta_authority_reference ?? '')) >= 8
            && mb_strlen(trim($supervisor->arta_authority_designation ?? '')) >= 3, 422,
            'The immediate supervisor authority record is incomplete.');
        $evidence = trim($input['supervisorApprovalReference'] ?? '');
        abort_if(mb_strlen($evidence) < 8, 422, 'Provide the written approval evidence reference.');
        return ['immediateSupervisorId'=>$supervisor->id,'immediateSupervisor'=>$supervisor->full_name,
            'supervisorDesignation'=>$supervisor->arta_authority_designation,
            'supervisorAuthorityReference'=>$supervisor->arta_authority_reference,
            'approvalEvidenceReference'=>$evidence];
    }
}
