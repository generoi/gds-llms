<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Markdown\Converter;

class GravityFormsPluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            class_exists('GFAPI') && function_exists('gravity_form'),
            'Gravity Forms',
            commercial: true,
        );
    }

    public function test_real_gravity_forms_markup_strips_honeypot_and_hidden_fields_and_spaces_required_marker(): void
    {
        $formId = \GFAPI::add_form([
            'title' => 'Contact Us',
            'enableHoneypot' => true,
            'fields' => [
                [
                    'id' => 1,
                    'type' => 'text',
                    'label' => 'Full Name',
                    'isRequired' => true,
                    'visibility' => 'visible',
                ],
                [
                    'id' => 2,
                    'type' => 'email',
                    'label' => 'Email Address',
                    'isRequired' => false,
                    'visibility' => 'visible',
                ],
                [
                    'id' => 3,
                    'type' => 'text',
                    'label' => 'Internal Tracking',
                    'visibility' => 'hidden',
                ],
            ],
        ]);

        $this->assertIsInt($formId);

        $html = (string) gravity_form($formId, true, false, false, null, false, 0, false);
        $this->assertStringContainsString('gform_validation_container', $html);
        $this->assertStringContainsString('gfield_visibility_hidden', $html);

        $markdown = (new Converter('https://example.com/contact/'))->fragment($html);

        $this->assertStringContainsString('Contact Us', $markdown);
        $this->assertStringContainsString('Email Address', $markdown);
        $this->assertMatchesRegularExpression('/Full Name\s+\(/', $markdown);
        $this->assertStringNotContainsString('Full Name(', $markdown);
        $this->assertStringNotContainsString('Internal Tracking', $markdown);
        $this->assertStringNotContainsString('Comments', $markdown);
    }
}
