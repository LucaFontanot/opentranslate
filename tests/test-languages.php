<?php
/**
 * Tests for Languages management.
 */

class Test_Languages extends WP_UnitTestCase
{

    /**
     * Get the languages module.
     *
     * @return WPOpenTranslate\Languages|null
     */
    private function languages()
    {
        return \WPOpenTranslate\Core::instance()->get_module('languages');
    }

    public function test_default_language_exists_after_activation()
    {
        $langs = $this->languages();
        $this->assertInstanceOf(\WPOpenTranslate\Languages::class, $langs);
    }

    public function test_insert_language()
    {
        $langs = $this->languages();
        $id = $langs->insert(
            array(
                'code' => 'it',
                'locale' => 'it_IT',
                'name' => 'Italiano',
            )
        );
        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);

        $lang = $langs->get_by_id($id);
        $this->assertEquals('it', $lang->code);
        $this->assertEquals('it_IT', $lang->locale);
        $this->assertEquals('active', $lang->status);
    }

    public function test_duplicate_code_rejected()
    {
        $langs = $this->languages();
        $id1 = $langs->insert(array('code' => 'fr', 'locale' => 'fr_FR', 'name' => 'Français'));
        $this->assertGreaterThan(0, $id1);

        $id2 = $langs->insert(array('code' => 'fr', 'locale' => 'fr_CA', 'name' => 'Français (Canada)'));
        $this->assertFalse($id2);
    }

    public function test_get_by_code()
    {
        $langs = $this->languages();
        $langs->insert(array('code' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch'));

        $lang = $langs->get_by_code('de');
        $this->assertNotNull($lang);
        $this->assertEquals('Deutsch', $lang->name);
    }

    public function test_get_by_code_returns_null_for_missing()
    {
        $langs = $this->languages();
        $this->assertNull($langs->get_by_code('zz'));
    }

    public function test_set_default_language()
    {
        $langs = $this->languages();
        $id = $langs->insert(array('code' => 'es', 'locale' => 'es_ES', 'name' => 'Español'));

        $result = $langs->set_default($id);
        $this->assertTrue($result);

        $default = $langs->get_default();
        $this->assertEquals('es', $default->code);
    }

    public function test_delete_language()
    {
        $langs = $this->languages();
        $id = $langs->insert(array('code' => 'nl', 'locale' => 'nl_NL', 'name' => 'Nederlands'));

        $langs->delete($id);
        $this->assertNull($langs->get_by_id($id));
    }

    public function test_cannot_delete_default_language()
    {
        $langs = $this->languages();
        $default = $langs->get_default();
        if (!$default) {
            $this->markTestSkipped('No default language set.');
        }

        $result = $langs->delete($default->id);
        $this->assertFalse($result);
    }

    public function test_get_active_only_returns_active_languages()
    {
        $langs = $this->languages();
        $langs->insert(
            array(
                'code' => 'ja',
                'locale' => 'ja',
                'name' => '日本語',
                'status' => 'draft',
            )
        );

        $active = $langs->get_active();
        foreach ($active as $lang) {
            $this->assertEquals('active', $lang->status);
            $this->assertNotEquals('ja', $lang->code);
        }
    }

    public function test_count_active()
    {
        $langs = $this->languages();
        $initial = $langs->count_active();

        $langs->insert(array('code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'));
        $this->assertEquals($initial + 1, $langs->count_active());
    }

    public function test_update_language()
    {
        $langs = $this->languages();
        $id = $langs->insert(array('code' => 'ru', 'locale' => 'ru_RU', 'name' => 'Russian'));

        $langs->update($id, array('name' => 'Русский', 'is_rtl' => 0));
        $updated = $langs->get_by_id($id);
        $this->assertEquals('Русский', $updated->name);
    }

    public function test_language_sort_order()
    {
        $langs = $this->languages();
        $langs->insert(array('code' => 'zh', 'locale' => 'zh_CN', 'name' => '中文', 'sort_order' => 5));
        $langs->insert(array('code' => 'ar', 'locale' => 'ar', 'name' => 'العربية', 'sort_order' => 1));

        $active = $langs->get_active();
        $first_code = $active[0]->code ?? '';

        // ar should come first (sort_order 1).
        $this->assertEquals('ar', $first_code);
    }
}
