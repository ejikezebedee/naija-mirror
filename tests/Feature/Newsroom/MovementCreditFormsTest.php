<?php

namespace Tests\Feature\Newsroom;

use App\Services\Newsroom\MovementChecks;
use Tests\TestCase;

/**
 * Two credit forms the server wrongly refused in the 2026-12-13 rerun (newsroom run log, packages m20 and m14):
 *  - a job title before the credited name in a headline ("Minister Natalius Pigai says ...");
 *  - a credit verb after another verb of speaking ("Mahrang Baloch pointed to reports ..., alleged that ...").
 * The negative cases show that nothing else became looser: a former or rival office holder, a verb in front of the
 * title, a verb of doing before the credit, and a bare ", said police" are still not the party's credit.
 */
class MovementCreditFormsTest extends TestCase
{
    public function test_a_job_title_before_the_name_credits_the_person_in_a_headline(): void
    {
        $credited = [
            ['Minister Natalius Pigai says he plans Kendari reconciliation talks as Benny Wenda says he is worried', 'Natalius Pigai'],
            ['Governor Charles Soludo says the sit-at-home has ended', 'Charles Soludo'],
            ['President Bola Tinubu says talks will continue', 'Bola Tinubu'],
            ['Spokesman Emma Powerful says IPOB did not order the attack', 'Emma Powerful'],
            ['Deputy Governor Ada Obi says the curfew stays', 'Ada Obi'],
            ['Indonesian Human Rights Minister Natalius Pigai says he plans talks', 'Natalius Pigai'],
            ['Oba Francis Alao tells Sunday Igboho to tread with caution', 'Francis Alao'],
            ['Gen. Christopher Musa says troops will stay', 'Christopher Musa'],
            ['Talks to resume in Kendari, Minister Natalius Pigai says', 'Natalius Pigai'],
            ['Minister Natalius Pigai: talks will resume in Kendari', 'Natalius Pigai'],
        ];
        foreach ($credited as [$headline, $name]) {
            $this->assertTrue(MovementChecks::headlineAttributes($headline, [$name]), $headline);
        }
        // Without a title, as before.
        $this->assertTrue(MovementChecks::headlineAttributes('Natalius Pigai says he plans talks', ['Natalius Pigai']));
    }

    public function test_a_title_that_negates_or_opposes_or_hides_a_verb_still_does_not_credit(): void
    {
        $refused = [
            ['Former Minister Natalius Pigai says he plans talks', 'Natalius Pigai'],
            ['Ex-Governor Charles Soludo says the sit-at-home has ended', 'Charles Soludo'],
            ['Rival Governor Charles Soludo says the sit-at-home has ended', 'Charles Soludo'],
            ['Police arrest Minister Natalius Pigai, says he plans talks', 'Natalius Pigai'],
            ['Critics of Minister Natalius Pigai say talks failed', 'Natalius Pigai'],
            ['Talks resume in Kendari as Minister Natalius Pigai says he is hopeful', 'Natalius Pigai'],
            ['Minister Natalius Pigai plans talks in Kendari', 'Natalius Pigai'],
        ];
        foreach ($refused as [$headline, $name]) {
            $this->assertFalse(MovementChecks::headlineAttributes($headline, [$name]), $headline);
        }
    }

    public function test_a_credit_verb_after_another_verb_of_speaking_credits_the_speaker(): void
    {
        $credited = [
            // m14 (2026-12-13), word for word.
            'Mahrang Baloch pointed to reports of mutilated bodies found across Balochistan, alleged that people were held in torture '
                .'facilities, and described what she called a continuing pattern of extrajudicial killings and collective punishment.',
            'IPOB denied the attack and said security agents staged it.',
            'The Polisario Front condemned the raid, and claimed that Moroccan forces fired first.',
            'MASSOB urged calm, alleged that soldiers had beaten traders, and asked for an inquiry.',
        ];
        $names = ['Mahrang Baloch', 'IPOB', 'Polisario Front', 'MASSOB'];
        foreach ($credited as $i => $sentence) {
            $this->assertTrue(MovementChecks::attributesTo($sentence, $names[$i]), $sentence);
        }
    }

    public function test_a_verb_of_doing_or_another_speaker_still_does_not_credit(): void
    {
        $refused = [
            // A verb of doing before the credit verb: the attack is still stated as fact.
            ['IPOB attacked the village and said it was revenge.', 'IPOB'],
            // The credit belongs to another speaker.
            ['IPOB condemned the attack, said police.', 'IPOB'],
            ['IPOB condemned the attack, police alleged that the group planned it.', 'IPOB'],
            // A critic, or the party as the object.
            ['IPOB critics pointed to reports of killings, alleged that the group ordered them.', 'IPOB'],
            ['Police pointed to IPOB, alleged that it ordered the killings.', 'IPOB'],
            // No credit verb at all.
            ['Mahrang Baloch pointed to reports of mutilated bodies found across Balochistan.', 'Mahrang Baloch'],
        ];
        foreach ($refused as [$sentence, $name]) {
            $this->assertFalse(MovementChecks::attributesTo($sentence, $name), $sentence);
        }
    }

    public function test_the_m14_claim_is_now_attributed_in_its_body(): void
    {
        $claim = 'Mahrang Baloch said she pointed to reports of mutilated bodies found across Balochistan, alleged that people were held in torture facilities.';
        $body = 'Mahrang Baloch said the international community should go further than issuing statements on enforced disappearances in Pakistan. '
            .'Mahrang Baloch pointed to reports of mutilated bodies found across Balochistan, alleged that people were held in torture facilities, '
            .'and described what she called a continuing pattern of extrajudicial killings and collective punishment.';
        $this->assertSame([], MovementChecks::unattributedSentences($claim, 'Mahrang Baloch', $body));
        // Stated without her as the speaker, it is still refused.
        $this->assertNotSame([], MovementChecks::unattributedSentences($claim, 'Mahrang Baloch',
            'Reports describe mutilated bodies found across Balochistan, and people were held in torture facilities.'));
    }
}
