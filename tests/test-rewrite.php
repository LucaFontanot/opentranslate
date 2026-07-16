<?php
/**
 * Tests for Rewrite (URL handling, slug translation).
 */

class Test_Rewrite extends WP_UnitTestCase
{

    /**
     * Get rewrite module.
     *
     * @return WPOpenTranslate\Rewrite
     */
    private function rewrite()
    {
        return \WPOpenTranslate\Core::instance()->get_module('rewrite');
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

    public function test_slug_translation_save_and_retrieve()
    {
        $rewrite = $this->rewrite();
        $langs = $this->languages();

        $lang_id = $langs->insert(array('code' => 'it', 'locale' => 'it_IT', 'name' => 'Italiano'));

        // Create a test post.
        $post_id = $this->factory->post->create(
            array(
                'post_title' => 'Test Product',
                'post_type' => 'post',
                'post_name' => 'test-product',
            )
        );

        $saved = $rewrite->set_translated_slug($post_id, 'post', $lang_id, 'prodotto-test');
        $this->assertTrue($saved);

        $retrieved = $rewrite->get_translated_slug($post_id, 'post', $lang_id);
        $this->assertEquals('prodotto-test', $retrieved);
    }

    public function test_get_translated_slug_returns_empty_for_nonexistent()
    {
        $rewrite = $this->rewrite();
        $result = $rewrite->get_translated_slug(999999, 'post', 1);
        $this->assertEmpty($result);
    }

    public function test_slug_translation_upsert()
    {
        $rewrite = $this->rewrite();
        $langs = $this->languages();

        $lang_id = $langs->insert(array('code' => 'fr', 'locale' => 'fr_FR', 'name' => 'Français'));
        $post_id = $this->factory->post->create(array('post_name' => 'hello-world'));

        $rewrite->set_translated_slug($post_id, 'post', $lang_id, 'bonjour-monde');
        $rewrite->set_translated_slug($post_id, 'post', $lang_id, 'salut-tout-le-monde');

        $this->assertEquals('salut-tout-le-monde', $rewrite->get_translated_slug($post_id, 'post', $lang_id));
    }

    public function test_query_var_registered()
    {
        $this->assertContains('wpot_lang', $GLOBALS['wp']->public_query_vars);
    }

    public function test_subdomain_detection_returns_null_without_match()
    {
        $rewrite = $this->rewrite();
        $result = $rewrite->detect_from_subdomain();
        // In test environment, HTTP_HOST isn't a language subdomain.
        $this->assertNull($result);
    }

    public function test_url_mode_defaults_to_prefix()
    {
        $rewrite = $this->rewrite();
        $this->assertEquals('prefix', $rewrite->get_url_mode());
        $this->assertFalse($rewrite->is_subdomain_mode());
    }

    public function test_build_subdomain_url()
    {
        $rewrite = $this->rewrite();
        $langs = $this->languages();

        $lang_id = $langs->insert(array('code' => 'it', 'locale' => 'it_IT', 'name' => 'Italiano'));
        $lang = $langs->get_by_id($lang_id);

        $url = $rewrite->build_subdomain_url($lang, '/pagina/');
        $this->assertStringContainsString('it.', $url);
        $this->assertStringContainsString('/pagina/', $url);
    }
}
