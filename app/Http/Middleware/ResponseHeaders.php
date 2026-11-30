<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class ResponseHeaders {
 public function handle(Request $request,Closure $next){
  $r=$next($request);
  $r->headers->set('X-Content-Type-Options','nosniff');$r->headers->set('X-Frame-Options','DENY');$r->headers->set('Referrer-Policy','strict-origin-when-cross-origin');
  $r->headers->set('Permissions-Policy','camera=(), microphone=(), geolocation=()');
  $r->headers->set('Content-Security-Policy',"default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
  if($request->is('admin','admin/*','login','search')||!config('site.indexable'))$r->headers->set('X-Robots-Tag','noindex, nofollow');
  if($request->is('admin','admin/*','login'))$r->headers->set('Cache-Control','private, no-store');
  return $r;
 }
}
