<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
class LoginController {
 public function form(){return view('admin.login');}
 public function login(Request $request){$data=$request->validate(['email'=>'required|email|max:255','password'=>'required|string|max:72']);$data['email']=strtolower($data['email']);
 if(!Auth::attempt($data)){return back()->withErrors(['email'=>'Invalid sign-in details.'])->onlyInput('email');}
 if(!$request->user()->canEdit()){Auth::logout();$request->session()->invalidate();$request->session()->regenerateToken();return back()->withErrors(['email'=>'Invalid sign-in details.']);}
 $request->session()->regenerate();return redirect()->route('admin.dashboard');}
 public function logout(Request $request){Auth::logout();$request->session()->invalidate();$request->session()->regenerateToken();return redirect()->route('home');}
}
