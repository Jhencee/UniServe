<?php
namespace App\Http\Controllers;

use App\Support\ArtaReadiness;
use App\Support\StaffAuth;
use Illuminate\Http\Request;

final class ArtaReadinessController extends Controller
{
    public function index(Request $request)
    {
        StaffAuth::user($request, 'SUPER_ADMIN');

        return response()->json(ArtaReadiness::assessment($request->query('date')));
    }
}
