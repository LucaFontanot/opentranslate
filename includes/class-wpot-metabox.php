<?php
/**
 * Post editor metabox — translate slugs per language directly from the edit screen.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate;

/**
 * Metabox class.
 */
class Metabox
{

    /**
     * Languages instance.
     *
     * @var Languages
     */
    private $languages;

    /**
     * Rewrite instance.
     *
     * @var Rewrite
     */
    private $rewrite;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->languages = Core::instance()->get_module('languages');
        $this->rewrite = Core::instance()->get_module('rewrite');

        add_action('add_meta_boxes', array($this, 'register_metabox'));
        add_action('save_post', array($this, 'save_slugs'), 10, 2);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }

    /**
     * Register the slug translation metabox.
     */
    public function register_metabox()
    {
        $languages = $this->languages ? $this->languages->get_active() : array();
        $default = $this->languages ? $this->languages->get_default() : null;

        // Only show if we have multiple active languages.
        if (count($languages) < 2) {
            return;
        }

        $post_types = get_post_types(array('public' => true), 'names');
        foreach ($post_types as $post_type) {
            add_meta_box(
                'wpot-slug-translations',
                __('Translated Slugs — OpenTranslate', 'wp-opentranslate'),
                array($this, 'render_metabox'),
                $post_type,
                'side',
                'default'
            );
        }
    }

    /**
     * Render the metabox content.
     *
     * @param WP_Post $post Post object.
     */
    public function render_metabox($post)
    {
        $languages = $this->languages->get_active();
        $default = $this->languages->get_default();

        if (empty($languages)) {
            echo '<p>' . esc_html__('No languages configured.', 'wp-opentranslate') . '</p>';
            return;
        }

        wp_nonce_field('wpot_save_slugs', 'wpot_slugs_nonce');

        echo '<div class="wpot-slug-fields">';

        foreach ($languages as $lang) {
            // Skip default language — slug is the post_name.
            if ($default && (int)$lang->id === (int)$default->id) {
                echo '<div class="wpot-slug-row">';
                echo '<label><strong>' . esc_html($lang->name) . '</strong> ';
                echo '<span class="wpot-badge wpot-badge-default">' . esc_html__('Default', 'wp-opentranslate') . '</span>';
                echo '</label>';
                echo '<input type="text" class="widefat" value="' . esc_attr($post->post_name) . '" readonly disabled>';
                echo '<p class="description">' . esc_html__('The original slug (uneditable here).', 'wp-opentranslate') . '</p>';
                echo '</div>';
                continue;
            }

            $current_slug = '';
            if ($this->rewrite) {
                $current_slug = $this->rewrite->get_translated_slug($post->ID, $post->post_type, $lang->id);
            }

            echo '<div class="wpot-slug-row" style="margin-bottom:12px;">';
            echo '<label for="wpot_slug_' . esc_attr($lang->code) . '"><strong>' . esc_html($lang->name) . '</strong></label>';
            echo '<input type="text" id="wpot_slug_' . esc_attr($lang->code) . '" ';
            echo 'name="wpot_slugs[' . esc_attr($lang->id) . ']" ';
            echo 'class="widefat wpot-slug-input" ';
            echo 'value="' . esc_attr($current_slug ?? '') . '" ';
            echo 'data-lang-code="' . esc_attr($lang->code) . '" ';
            echo 'placeholder="' . esc_attr($post->post_name) . '" ';
            echo 'pattern="[a-z0-9\-]+" ';
            echo 'title="' . esc_attr__('Lowercase letters, numbers, and hyphens only.', 'wp-opentranslate') . '">';
            echo '<p class="description">';
            printf(
            /* translators: %s: URL prefix like /it/ */
                esc_html__('URL: %s', 'wp-opentranslate'),
                '<code>/' . esc_html($lang->code) . '/<span class="wpot-slug-preview">' . esc_html($current_slug ?: $post->post_name) . '</span>/</code>'
            );
            echo '</p>';
            echo '</div>';
        }

        echo '</div>';
    }

    /**
     * Save slug translations on post save.
     *
     * @param int $post_id Post ID.
     * @param \WP_Post $post Post object.
     */
    public function save_slugs($post_id, $post)
    {
        // Verify nonce.
        if (!isset($_POST['wpot_slugs_nonce']) ||
            !wp_verify_nonce(sanitize_key($_POST['wpot_slugs_nonce']), 'wpot_save_slugs')) {
            return;
        }

        // Check permissions.
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        // Skip revisions and autosaves.
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        // Skip non-public post types.
        $post_type_obj = get_post_type_object($post->post_type);
        if (!$post_type_obj || !$post_type_obj->public) {
            return;
        }

        if (!isset($_POST['wpot_slugs']) || !is_array($_POST['wpot_slugs'])) {
            return;
        }

        if (!$this->rewrite) {
            return;
        }

        $slugs = array_map('sanitize_title', wp_unslash($_POST['wpot_slugs']));

        foreach ($slugs as $lang_id => $translated_slug) {
            $lang_id = (int)$lang_id;
            if (empty($translated_slug)) {
                // Remove slug translation if empty.
                $this->delete_slug($post_id, $post->post_type, $lang_id);
                continue;
            }
            $this->rewrite->set_translated_slug($post_id, $post->post_type, $lang_id, $translated_slug);

            // Also register as a translatable string.
            $store = Core::instance()->get_module('string_store');
            if ($store) {
                $store->find_or_create_string(
                    $post->post_name,
                    'post:' . $post_id . ':slug',
                    'slug',
                    $post_id
                );
            }
        }
    }

    /**
     * Delete a slug translation.
     *
     * @param int $object_id Post/term ID.
     * @param string $object_type Post type.
     * @param int $language_id Language ID.
     */
    private function delete_slug($object_id, $object_type, $language_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wpot_slugs';
        $wpdb->delete(
            $table,
            array(
                'object_id' => $object_id,
                'object_type' => $object_type,
                'language_id' => $language_id,
            ),
            array('%d', '%s', '%d')
        );
    }

    /**
     * Enqueue metabox scripts.
     *
     * @param string $hook Admin page hook.
     */
    public function enqueue_scripts($hook)
    {
        if (!in_array($hook, array('post.php', 'post-new.php'), true)) {
            return;
        }

        wp_add_inline_script(
            'wpot-admin',
            '
			document.addEventListener("DOMContentLoaded", function() {
				var slugInputs = document.querySelectorAll(".wpot-slug-input");

				// Update a single input\'s preview.
				function updatePreview(input) {
					var preview = input.parentNode.querySelector(".wpot-slug-preview");
					if (preview) {
						preview.textContent = input.value || input.placeholder;
					}
				}

				// Update all slug placeholder values to match the new base slug.
				function updateAllPlaceholders(newSlug) {
					slugInputs.forEach(function(inp) {
						inp.placeholder = newSlug;
						updatePreview(inp);
					});
				}

				// Get the current base slug from the editor.
				function getBaseSlug() {
					// Classic editor: #editable-post-name or #post_name.
					var classicEl = document.getElementById("editable-post-name") || document.getElementById("post_name");
					if (classicEl && classicEl.value) {
						return classicEl.value.trim();
					}
					// Gutenberg: try wp.data first.
					if (window.wp && wp.data && wp.data.select("core/editor")) {
						var slug = wp.data.select("core/editor").getEditedPostSlug();
						if (slug) return slug;
					}
					// Gutenberg fallback: DOM scrape the permalink label.
					var permalinkLabel = document.querySelector(".edit-post-post-link__link");
					if (permalinkLabel) {
						// The label shows the full URL; extract the slug (last segment).
						var text = permalinkLabel.textContent || "";
						var parts = text.replace(/\\/$/, "").split("/");
						var last = parts[parts.length - 1];
						if (last && !last.includes(".") && last.length > 0) return last;
					}
					return null;
				}

				// Attach input listeners to slug translation fields.
				slugInputs.forEach(function(input) {
					input.addEventListener("input", function() {
						updatePreview(input);
					});
				});

				// Watch for base slug changes.
				var lastSlug = getBaseSlug();

				// Method 1: Gutenberg data store subscription.
				if (window.wp && wp.data && wp.data.select && wp.data.select("core/editor")) {
					wp.data.subscribe(function() {
						var newSlug = wp.data.select("core/editor").getEditedPostSlug();
						if (newSlug && newSlug !== lastSlug) {
							lastSlug = newSlug;
							updateAllPlaceholders(newSlug);
						}
					});
				}

				// Method 2: Classic editor input listener.
				var classicSlug = document.getElementById("editable-post-name") || document.getElementById("post_name");
				if (classicSlug) {
					classicSlug.addEventListener("input", function() {
						var newSlug = this.value.trim();
						if (newSlug && newSlug !== lastSlug) {
							lastSlug = newSlug;
							updateAllPlaceholders(newSlug);
						}
					});
				}

				// Method 3: MutationObserver fallback for Gutenberg permalink UI.
				var observer = new MutationObserver(function() {
					var newSlug = getBaseSlug();
					if (newSlug && newSlug !== lastSlug) {
						lastSlug = newSlug;
						updateAllPlaceholders(newSlug);
					}
				});
				var permalinkArea = document.querySelector(".edit-post-post-link__link");
				if (permalinkArea) {
					observer.observe(permalinkArea, { characterData: true, subtree: true, childList: true });
				}
				// Also observe the whole sidebar for when the permalink panel appears.
				var sidebar = document.querySelector(".edit-post-sidebar") || document.querySelector(".interface-interface-skeleton__sidebar");
				if (sidebar) {
					observer.observe(sidebar, { childList: true, subtree: true });
				}
			});
			'
        );
    }
}
