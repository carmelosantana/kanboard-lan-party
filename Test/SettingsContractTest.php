<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Core\Http\Response;
use Kanboard\Plugin\LanParty\Controller\ModerationController;
use Kanboard\Plugin\LanParty\Model\EventModel;
use Kanboard\Plugin\LanParty\Model\ScoreModel;
use Kanboard\Plugin\LanParty\Plugin;
use KanboardTests\units\Base;

class SettingsContractTest extends Base
{
    use EndpointHarness;

    public function testModerationRendersTheSettingsContract(): void
    {
        (new Plugin($this->container))->initialize();
        $this->setUpEndpoints();
        $admin = $this->container['userModel']->getById(1);
        $admin['timezone'] = 'America/New_York';
        $this->container['userSession']->initialize($admin);
        $db = $this->container['db'];
        $db->table(ScoreModel::TABLE)->insert([
            'game_slug' => 'arcade', 'user_id' => 2, 'score' => 50, 'created_at' => time(),
        ]);
        $events = new EventModel($this->container);
        $events->save(null, 'League night', strtotime('2024-01-15 14:30:00 UTC'), strtotime('2099-01-15 15:45:15 UTC'), 'arcade', 1);
        $events->save(null, 'Previous league', 100, 200, null, 1);
        $events->save(null, 'Guest game', 100, 200, 'unlisted', 1);
        $id = $db->table(EventModel::TABLE)->eq('title', 'Guest game')->findOne()['id'];

        $this->get(['event_id' => (string) $id]);
        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function (string $output) use (&$html) { $html = $output; });
        $this->container['response'] = $response;
        (new ModerationController($this->container))->index();

        $selector = '#config-section .sidebar-content';
        $this->assertSettingsContract($html, 'split', $selector, false);

        $content = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
        $this->assertStringContainsString('Choosing a player removes their scores for this game across all seasons.',
            $content->querySelector('[data-slot="settings-intro"]')->textContent);
        $sections = $content->querySelectorAll('[data-slot="settings-section"]');
        $this->assertCount(2, $sections);
        $eventsSection = $sections->item(0);
        $this->assertTrue($eventsSection->hasAttribute('data-own-actions'));
        $records = $eventsSection->querySelectorAll('[data-slot="record-list"] [data-part="record"]');
        $this->assertCount(3, $records);
        $running = $records->item(0);
        $this->assertSame('League night', trim($running->querySelector('[data-part="title"]')->textContent));
        $this->assertStringContainsString('Arcade', $running->querySelector('[data-part="meta"]')->textContent);
        $this->assertStringContainsString('2024-01-15 09:30:00', $running->textContent);
        $this->assertStringContainsString('2099-01-15 10:45:15', $running->textContent);
        $this->assertStringContainsString('All games', $records->item(2)->textContent);
        $this->assertCount(1, $running->querySelectorAll('form[method="post"][action*="action=endEvent"]'));
        $this->assertCount(1, $eventsSection->querySelectorAll('form[method="post"][action*="action=endEvent"]'));
        $eventForm = $eventsSection->querySelector('form[method="post"][action*="action=saveEvent"]');
        $this->assertNotNull($eventForm);
        $this->assertCount(4, $eventForm->querySelectorAll('[data-slot="setting"][data-width="md"]'));
        $this->assertSame('All games', trim($eventForm->querySelector('select option:first-child')->textContent));
        $this->assertNotNull($eventForm->querySelector('select option[value="unlisted"][selected]'));
        $this->assertCount(2, $eventForm->querySelectorAll('input[type="datetime-local"]'));
        $this->assertSame(2, substr_count($eventForm->textContent, 'Times are in America/New_York.'));
        $submit = $eventForm->querySelector('.form-actions > button[type="submit"].btn.btn-blue');
        $this->assertNotNull($submit);
        $this->assertSame('Save event', trim($submit->textContent));
        $this->assertSame('Cancel', trim($eventForm->querySelector('a')->textContent));

        $danger = $sections->item(1);
        $this->assertSame('danger', $danger->getAttribute('data-tone'));
        $selectionForm = $danger->querySelector('form[method="get"][action*="action=confirmRemove"]');
        $this->assertNotNull($selectionForm);
        $this->assertCount(2, $selectionForm->querySelectorAll('[data-slot="setting"][data-width="md"]'));
        $this->assertStringContainsString('Only games that keep scores are listed.', $selectionForm->textContent);
        $this->assertStringContainsString("Leave empty to reset this season's board.", $selectionForm->textContent);
        $submit = $selectionForm->querySelector('.form-actions > button[type="submit"].btn.btn-blue');
        $this->assertNotNull($submit);
        $this->assertSame('Remove scores…', trim($submit->textContent));

        foreach ($content->querySelectorAll('[data-slot="setting"]') as $row) {
            $label = $row->querySelector('label[for]');
            $this->assertNotNull($label);
            $control = $row->querySelector('[data-part="control"] [id="'.$label->getAttribute('for').'"]');
            $this->assertNotNull($control);
            $this->assertSame('control', $control->getAttribute('data-slot'), $control->id);
            if ($control->hasAttribute('required')) {
                $error = $control->parentElement->querySelector('p[data-part="error"][hidden]');
                $this->assertNotNull($error, $control->id);
                $this->assertSame('', $error->textContent, $control->id);
            }
        }
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, bool $stores = true): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        if ($stores) {
            $this->assertCount(1, $forms);
            $form = $forms->item(0);
            $this->assertTrue($page->contains($form));
            $this->assertCount(1, $bars);
            $bar = $bars->item(0);
            $this->assertTrue($form->contains($bar));
            $this->assertTrue($bar->classList->contains('form-actions'));
            $submit = $bar->querySelector('button[type="submit"]');
            $this->assertNotNull($submit);
            $this->assertSame('Save', trim($submit->textContent));
        } else {
            $this->assertCount(0, $forms);
            $this->assertCount(0, $bars);
        }

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
