<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Twelve sections still showed the seeder's filler sentence ("Reporting, context and perspectives on Politics.") to
 * readers and to search engines. Each gets a sentence that says what it covers. Only a row that still holds the filler is
 * changed, so a text an editor wrote stays; down() puts the filler back only where our sentence still stands.
 */
return new class extends Migration
{
    private const TEXTS = [
        'politics' => 'Who holds power in Nigeria and what they do with it: the Presidency, the National Assembly, the states, the courts and the parties.',
        'business' => 'Money and work in Nigeria and Africa: the naira, prices, jobs, companies, oil, farming and trade.',
        'technology' => 'Phones, the internet, start-ups, online safety and the rules that shape them, in Nigeria and beyond.',
        'africa' => 'News from across the continent, from Cairo to Cape Town, country by country.',
        'world' => 'What is happening outside Africa and why it matters: wars, elections, disasters and diplomacy.',
        'education' => 'Schools, universities, exams, strikes and scholarships, and the people who teach and learn.',
        'science' => 'Discoveries, space, climate and the environment, explained in plain words.',
        'health' => 'Outbreaks, hospitals, medicines and public health, with our sources named. This is news, not medical advice.',
        'culture' => 'Traditions, faith, books, art, film and fashion, and the people who keep them alive.',
        'entertainment' => 'Music, Nollywood, television and the stars people talk about, reported with sources.',
        'sports' => 'The Super Eagles and the Super Falcons, the leagues, athletics, boxing and Nigerian players abroad.',
        'opinion' => 'Arguments and comment, always marked as opinion and kept apart from our news reporting.',
    ];

    public function up(): void
    {
        foreach (self::TEXTS as $slug => $text) {
            DB::table('categories')->where('slug', $slug)->where('description', $this->filler($slug))->update(['description' => $text]);
        }
    }

    public function down(): void
    {
        foreach (self::TEXTS as $slug => $text) {
            DB::table('categories')->where('slug', $slug)->where('description', $text)->update(['description' => $this->filler($slug)]);
        }
    }

    private function filler(string $slug): string
    {
        return 'Reporting, context and perspectives on '.ucfirst($slug).'.';
    }
};
