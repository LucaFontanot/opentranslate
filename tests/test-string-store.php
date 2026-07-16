<?php
/**
 * Tests for String Store (translation engine).
 */

class Test_String_Store extends WP_UnitTestCase
{

    /**
     * Get the store module.
     *
     * @return WPOpenTranslate\String_Store
     */
    private function store()
    {
        return \WPOpenTranslate\Core::instance()->get_module('string_store');
    }

    /**
     * Get languages module.
     *
     * @return WPOpenTranslate\Languages
     */
    private function languages()
    {
        return \WPOpenTranslate\Core::instance()->get_module('languages');
    }

    public function test_find_or_create_string_creates_new()
    {
        $store = $this->store();
        $string = $store->find_or_create_string('Hello World', 'post:1:title', 'content', 1);

        $this->assertNotNull($string);
        $this->assertEquals('Hello World', $string->original_text);
        $this->assertEquals('post:1:title', $string->context);
        $this->assertEquals('content', $string->source_type);
        $this->assertEquals(1, (int)$string->object_id);
        $this->assertEquals(md5('Hello World' . 'post:1:title'), $string->original_hash);
    }

    public function test_find_or_create_string_returns_existing()
    {
        $store = $this->store();
        $first = $store->find_or_create_string('Test String', 'test:context', 'content');
        $second = $store->find_or_create_string('Test String', 'test:context', 'content');

        $this->assertEquals($first->id, $second->id);
    }

    public function test_different_context_creates_different_string()
    {
        $store = $this->store();
        $first = $store->find_or_create_string('Same Text', 'context:a', 'content');
        $second = $store->find_or_create_string('Same Text', 'context:b', 'content');

        $this->assertNotEquals($first->id, $second->id);
    }

    public function test_translate_saves_and_retrieves()
    {
        $store = $this->store();
        $langs = $this->languages();

        // Ensure we have a target language.
        $target_id = $langs->insert(array('code' => 'it', 'locale' => 'it_IT', 'name' => 'Italiano'));
        $this->assertGreaterThan(0, $target_id);

        $string = $store->find_or_create_string('Good morning', 'test:greeting', 'content');
        $result = $store->translate($string->id, $target_id, 'Buongiorno', 'translated');

        $this->assertNotNull($result);
        $this->assertEquals('Buongiorno', $result->translated_text);
        $this->assertEquals('translated', $result->status);

        // Retrieve without re-saving.
        $retrieved = $store->translate($string->id, $target_id);
        $this->assertEquals('Buongiorno', $retrieved->translated_text);
    }

    public function test_translate_upserts()
    {
        $store = $this->store();
        $langs = $this->languages();

        $target_id = $langs->insert(array('code' => 'fr', 'locale' => 'fr_FR', 'name' => 'Français'));
        $string = $store->find_or_create_string('Hello', 'test:hello', 'content');

        // First save.
        $store->translate($string->id, $target_id, 'Bonjour', 'translated');

        // Update (upsert).
        $store->translate($string->id, $target_id, 'Salut', 'translated');

        $translation = $store->translate($string->id, $target_id);
        $this->assertEquals('Salut', $translation->translated_text);
    }

    public function test_delete_translation()
    {
        $store = $this->store();
        $langs = $this->languages();

        $target_id = $langs->insert(array('code' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch'));
        $string = $store->find_or_create_string('Delete me', 'test:delete', 'content');
        $store->translate($string->id, $target_id, 'Lösch mich', 'translated');

        $deleted = $store->delete_translation($string->id, $target_id);
        $this->assertTrue($deleted);

        $retrieved = $store->translate($string->id, $target_id);
        $this->assertNull($retrieved);
    }

    public function test_get_strings_with_filters()
    {
        $store = $this->store();
        $store->find_or_create_string('Content string', 'ctx:1', 'content');
        $store->find_or_create_string('Gettext string', 'ctx:2', 'gettext', null, 'woocommerce');

        $results = $store->get_strings(array('source_type' => 'gettext'));
        foreach ($results as $s) {
            $this->assertEquals('gettext', $s->source_type);
        }
    }

    public function test_get_strings_search()
    {
        $store = $this->store();
        $store->find_or_create_string('Unique keyword zebra', 'search:1', 'content');

        $results = $store->get_strings(array('search' => 'zebra'));
        $this->assertCount(1, $results);
    }

    public function test_get_stats()
    {
        $store = $this->store();
        $langs = $this->languages();

        $target_id = $langs->insert(array('code' => 'es', 'locale' => 'es_ES', 'name' => 'Español'));

        $string1 = $store->find_or_create_string('Stats 1', 'stats:1', 'content');
        $string2 = $store->find_or_create_string('Stats 2', 'stats:2', 'content');
        $store->translate($string1->id, $target_id, 'Estadística 1', 'translated');

        $stats = $store->get_stats($target_id);
        $this->assertEquals(1, $stats['translated']);
    }

    public function test_bulk_translate()
    {
        $store = $this->store();
        $langs = $this->languages();

        $target_id = $langs->insert(array('code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'));
        $s1 = $store->find_or_create_string('Bulk 1', 'bulk:1', 'content');
        $s2 = $store->find_or_create_string('Bulk 2', 'bulk:2', 'content');

        $count = $store->bulk_translate(
            array(
                array('string_id' => $s1->id, 'language_id' => $target_id, 'translated_text' => 'Em massa 1'),
                array('string_id' => $s2->id, 'language_id' => $target_id, 'translated_text' => 'Em massa 2'),
            )
        );

        $this->assertEquals(2, $count);
    }
}
