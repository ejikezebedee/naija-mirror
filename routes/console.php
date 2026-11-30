<?php
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
Artisan::command('mirror:staff {email} {--role=owner}',function(){
 $email=strtolower(trim($this->argument('email')));$role=$this->option('role');
 $name=$this->ask('Display name');$password=$this->secret('Password (at least 14 characters)');
 $v=Validator::make(compact('name','email','password','role'),['name'=>'required|string|max:120','email'=>'required|email|max:255|unique:users,email','password'=>'required|string|min:14|max:72','role'=>'required|in:owner,editor']);
 if($v->fails()){foreach($v->errors()->all() as $error)$this->error($error);return 1;}
 User::create(compact('name','email','password','role'));$this->info('Staff account created.');return 0;
})->purpose('Create a staff account without default credentials');
