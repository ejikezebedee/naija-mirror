<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class EditorialAccess {
 public function handle(Request $request,Closure $next){abort_unless($request->user()?->canEdit(),403);return $next($request);}
}
