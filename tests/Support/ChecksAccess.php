<?php

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * What a program can see of an accessible page: names, labels, headings, tables, landmarks. It follows rules of WCAG 2.2 A and AA,
 * but it cannot see colours, the order of the keyboard or whether a text is good; tests/perf/axe.js looks at a real browser.
 */
trait ChecksAccess
{
    /** @return list<string> what is wrong, in plain words */
    private function barriers(string $html): array
    {
        $page = new DOMDocument;
        @$page->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $path = new DOMXPath($page);
        $all = fn (string $query): array => array_values(array_filter(iterator_to_array($path->query($query) ?: []), fn ($e) => $e instanceof DOMElement));
        $wrong = [];
        $say = function (string $what, ?DOMElement $e = null) use (&$wrong, $page): void {
            $wrong[] = $what.($e === null ? '' : ': '.mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $page->saveHTML($e))), 0, 160));
        };

        $root = $all('/html')[0] ?? null;
        if ($root === null || $root->getAttribute('lang') === '') {
            $say('The page does not say its language');
        }
        if (trim($all('//head/title')[0]->textContent ?? '') === '') {
            $say('The page has no title');
        }

        $ids = [];
        foreach ($all('//*[@id]') as $e) {
            $id = $e->getAttribute('id');
            isset($ids[$id]) ? $say('Two things have the id "'.$id.'"') : $ids[$id] = $e;
        }
        foreach (['aria-labelledby', 'aria-describedby', 'aria-controls', 'for'] as $name) {
            foreach ($all('//*[@'.$name.']') as $e) {
                foreach (preg_split('/\s+/', trim($e->getAttribute($name))) ?: [] as $id) {
                    isset($ids[$id]) ?: $say($name.' points to "'.$id.'", which is not there', $e);
                }
            }
        }

        // The printed papers have no site around them, but every page of the site has one main part.
        if (count($all('//main')) !== 1) {
            $say('The page needs one main part, it has '.count($all('//main')));
        }
        $h1 = count($all('//main//h1'));
        $h1 === 1 ?: $say('The page needs one main heading, it has '.$h1);
        $last = 1;
        foreach ($all('//main//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]') as $e) {
            $level = (int) substr($e->tagName, 1);
            $level <= $last + 1 ?: $say('A heading skips from h'.$last.' to h'.$level, $e);
            $this->nameOf($e, $ids) !== '' ?: $say('An empty heading', $e);
            $last = $level;
        }

        foreach ($all('//img') as $e) {
            $e->hasAttribute('alt') ?: $say('A picture without alt', $e);
        }
        foreach ($all('//a[@href] | //button | //summary | //*[@role="button"]') as $e) {
            // The same link stands beside it in words: hidden for a screen reader, so the keyboard may not stop there either.
            if (($path->query('ancestor-or-self::*[@aria-hidden="true"]', $e) ?: null)?->length > 0) {
                $e->getAttribute('tabindex') === '-1' ?: $say('Hidden for a screen reader, but the keyboard stops there', $e);

                continue;
            }
            $this->nameOf($e, $ids) !== '' ?: $say('A link or button without a name', $e);
        }
        foreach ($all('//input[not(@type="hidden")] | //select | //textarea') as $e) {
            if (in_array($e->getAttribute('type'), ['submit', 'button', 'reset'], true)) {
                $e->getAttribute('value') !== '' ?: $say('A button without a name', $e);
            } elseif ($this->nameOf($e, $ids, true) === '' && ! $this->labelled($e, $path)) {
                $say('A box to fill in without a label', $e);
            }
        }
        foreach ($all('//input[@type="radio"]') as $e) {
            $in = $path->query('ancestor::fieldset[legend] | ancestor::*[(@role="group" or @role="radiogroup") and (@aria-label or @aria-labelledby)]', $e);
            ($in !== false && $in->length > 0) ?: $say('A choice whose question is not marked (fieldset and legend)', $e);
        }
        foreach ($all('//fieldset') as $e) {
            ($path->query('legend', $e) ?: null)?->length === 1 ?: $say('A fieldset without a legend', $e);
        }
        foreach ($all('//table') as $e) {
            ($path->query('.//th', $e) ?: null)?->length > 0 ?: $say('A table without headings', $e);
        }
        foreach ($all('//table//th') as $e) {
            $e->hasAttribute('scope') ?: $say('A table heading without scope', $e);
        }
        foreach ($all('//*[@tabindex]') as $e) {
            (int) $e->getAttribute('tabindex') <= 0 ?: $say('A tabindex above 0 breaks the order of the keyboard', $e);
        }
        foreach ($all('//dl/*') as $e) {
            in_array($e->tagName, ['dt', 'dd', 'div', 'script', 'template'], true) ?: $say('Something in a dl that does not belong there', $e);
        }
        foreach ($all('//ul/* | //ol/*') as $e) {
            in_array($e->tagName, ['li', 'script', 'template'], true) ?: $say('Something in a list that is no li', $e);
        }

        return $wrong;
    }

    /** @param  array<string, DOMElement>  $ids */
    private function nameOf(DOMElement $e, array $ids, bool $box = false): string
    {
        if (trim($e->getAttribute('aria-label')) !== '') {
            return trim($e->getAttribute('aria-label'));
        }
        $by = '';
        foreach (preg_split('/\s+/', trim($e->getAttribute('aria-labelledby'))) ?: [] as $id) {
            $by .= isset($ids[$id]) ? trim($ids[$id]->textContent) : '';
        }
        if ($by !== '' || $box) {
            return $by !== '' ? $by : trim($e->getAttribute('title'));
        }
        $text = trim($e->textContent);
        foreach ($e->getElementsByTagName('img') as $img) {
            $text .= trim($img->getAttribute('alt'));
        }
        foreach ($e->getElementsByTagName('svg') as $svg) {
            $text .= trim($svg->getAttribute('aria-label'));
        }

        return $text !== '' ? $text : trim($e->getAttribute('title'));
    }

    private function labelled(DOMElement $e, DOMXPath $path): bool
    {
        $id = $e->getAttribute('id');
        foreach ($id === '' ? [] : ($path->query('//label') ?: []) as $label) {
            if ($label instanceof DOMElement && $label->getAttribute('for') === $id && trim($label->textContent) !== '') {
                return true;
            }
        }

        return ($around = $path->query('ancestor::label', $e)) !== false && $around->length > 0 && trim($around->item(0)->textContent ?? '') !== '';
    }
}
