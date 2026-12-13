<?php
/**
 * @package Voceador
 */

use Voceador\Channels\Channel;
use Voceador\PostContext;
use Voceador\Settings;
use Voceador\Templates;

class TemplatesTest extends WP_UnitTestCase {

	private Templates $templates;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		$this->templates = new Templates( new Settings() );

		$author        = self::factory()->user->create( array( 'display_name' => 'Ana Autora' ) );
		$cat_a         = self::factory()->category->create( array( 'name' => 'Política' ) );
		$cat_b         = self::factory()->category->create( array( 'name' => 'Local' ) );
		$this->post_id = self::factory()->post->create(
			array(
				'post_title'    => 'Título con &amp; entidad',
				'post_excerpt'  => 'Extracto <strong>rico</strong> [shortcode]',
				'post_content'  => 'Contenido',
				'post_author'   => $author,
				'post_category' => array( $cat_a, $cat_b ),
				'post_date'     => '2026-09-22 10:00:00',
			)
		);
	}

	private function channel( array $settings = array() ): Channel {
		return new Channel(
			array(
				'id'       => 1,
				'type'     => 'facebook_page',
				'settings' => $settings,
			)
		);
	}

	public function test_renders_basic_placeholders_clean(): void {
		$post = get_post( $this->post_id );
		$out  = $this->templates->render( "{title}\n{excerpt}\n{permalink}\n{site_name}\n{author}", $post );

		$this->assertStringContainsString( 'Título con & entidad', $out );
		$this->assertStringContainsString( 'Extracto rico', $out );
		$this->assertStringNotContainsString( '<strong>', $out );
		$this->assertStringNotContainsString( '[shortcode]', $out );
		$this->assertStringContainsString( get_permalink( $post ), $out );
		$this->assertStringContainsString( get_bloginfo( 'name' ), $out );
		$this->assertStringContainsString( 'Ana Autora', $out );
	}

	public function test_category_placeholders_and_date(): void {
		$post = get_post( $this->post_id );

		$this->assertSame( 'Local', $this->templates->render( '{category}', $post ), 'Primera categoría por orden alfabético de WP.' );
		$this->assertSame( 'Local, Política', $this->templates->render( '{categories}', $post ) );
		update_option( 'date_format', 'd/m/Y' );
		$this->assertSame( '22/09/2026', $this->templates->render( '{date}', $post ) );
	}

	public function test_unknown_placeholders_and_extra(): void {
		$post = get_post( $this->post_id );

		$this->assertSame( '{nope} X', $this->templates->render( '{nope} {custom}', $post, array( 'custom' => 'X' ) ) );
	}

	public function test_social_message_fallback_chain(): void {
		$post = get_post( $this->post_id );
		$this->assertSame( 'Extracto rico', $this->templates->render( '{social_message}', $post ) );

		update_post_meta( $this->post_id, '_voceador_message_fb', 'Texto social' );
		$this->assertSame( 'Texto social', $this->templates->render( '{social_message}', get_post( $this->post_id ) ) );

		( new Settings() )->update( array( 'templates' => array( 'social_fallback' => array( 'title' ) ) ) );
		$this->assertSame( 'Título con & entidad', $this->templates->render( '{social_message}', get_post( $this->post_id ) ) );
	}

	public function test_caption_uses_settings_channel_override_and_filter(): void {
		$post = get_post( $this->post_id );

		$this->assertSame( "Título con & entidad\n\nExtracto rico", $this->templates->caption( $this->channel(), $post ) );

		$channel = $this->channel( array( 'templates' => array( 'caption' => 'FB: {title}' ) ) );
		$this->assertSame( 'FB: Título con & entidad', $this->templates->caption( $channel, $post ) );

		add_filter( 'voceador_caption', static fn( string $text, WP_Post $p, Channel $c ) => $text . ' #f', 10, 3 ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $p y $c forman parte de la firma del filtro voceador_caption.
		$this->assertSame( 'FB: Título con & entidad #f', $this->templates->caption( $channel, $post ) );
	}

	public function test_comment_and_max_length(): void {
		$post = get_post( $this->post_id );

		$this->assertSame( get_permalink( $post ), $this->templates->comment( $this->channel(), $post ) );

		$channel = $this->channel(
			array(
				'templates' => array(
					'caption'    => str_repeat( 'palabra ', 20 ),
					'max_length' => 30,
				),
			)
		);
		$caption = $this->templates->caption( $channel, $post );
		$this->assertLessThanOrEqual( 30, mb_strlen( $caption ) );
		$this->assertStringEndsWith( '…', $caption );
		$this->assertStringNotContainsString( 'palabr…', $caption, 'Recorta en un espacio, no a mitad de palabra.' );
	}

	public function test_truncate(): void {
		$this->assertSame( 'corto', Templates::truncate( 'corto', 10 ) );
		$this->assertSame( 'uno dos…', Templates::truncate( 'uno dos tres cuatro', 9 ) );
		$this->assertSame( 'abcdefgh…', Templates::truncate( 'abcdefghijkl', 9 ), 'Sin espacios recorta duro.' );
	}

	public function test_clean_strips_entity_encoded_markup(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Hola &lt;b&gt;negrita&lt;/b&gt; &amp;amp; fin' ) );
		$post    = get_post( $post_id );

		$this->assertSame( 'Hola negrita & fin', $this->templates->render( '{title}', $post ) );
	}

	public function test_render_only_resolves_used_placeholders(): void {
		$post  = get_post( $this->post_id );
		$calls = 0;

		add_filter(
			'get_shortlink',
			static function () use ( &$calls ) {
				++$calls;
				return 'SHORT';
			},
			10,
			4
		);

		$this->templates->render( '{title}', $post );
		$this->assertSame( 0, $calls, 'render() no debe calcular marcadores que no aparecen en la plantilla.' );

		$out = $this->templates->render( '{shortlink}', $post );
		$this->assertSame( 1, $calls );
		$this->assertSame( 'SHORT', $out );
	}

	public function test_default_caption_is_title_and_social_message_falling_back_to_excerpt(): void {
		$post = get_post( $this->post_id );
		$this->assertSame( "Título con & entidad\n\nExtracto rico", $this->templates->caption( $this->channel(), $post ) );

		update_post_meta( $this->post_id, '_voceador_message_fb', 'Hola' );
		$this->assertSame( "Título con & entidad\n\nHola", $this->templates->caption( $this->channel(), get_post( $this->post_id ) ) );
	}

	public function test_tags_hashtags_keep_accents_and_drop_symbols(): void {
		wp_set_post_tags( $this->post_id, array( 'Ciudad de México', 'C++', '' ) );
		$this->assertSame( '#CiudaddeMéxico #C', $this->templates->render( '{tags_hashtags}', get_post( $this->post_id ) ) );
	}

	public function test_date_uses_site_date_format(): void {
		update_option( 'date_format', 'j F Y' );
		$this->assertSame( '22 ' . wp_date( 'F', strtotime( '2026-09-22' ) ) . ' 2026', $this->templates->render( '{date}', get_post( $this->post_id ) ) );
	}

	private function utm_channel(): Channel {
		return new Channel(
			array(
				'id'       => 1,
				'type'     => 'facebook_page',
				'alias'    => 'Micrófono',
				'settings' => array( 'templates' => array( 'utm' => 'utm_source=facebook&utm_campaign={channel_alias}' ) ),
			)
		);
	}

	public function test_permalink_gets_channel_utm_with_placeholders(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$post = get_post( $this->post_id );
		$out  = $this->templates->render( '{permalink}', $post, array(), null, $this->utm_channel() );
		$this->assertSame( get_permalink( $post ) . '?utm_source=facebook&utm_campaign=Micr%C3%B3fono', $out );
		$this->assertSame( get_permalink( $post ), $this->templates->render( '{permalink}', $post ), 'Sin canal no hay UTM.' );
	}

	public function test_utm_appends_with_ampersand_when_permalink_has_query(): void {
		update_option( 'permalink_structure', '' );
		$post = get_post( $this->post_id );
		$out  = $this->templates->comment( $this->utm_channel(), $post );
		$this->assertSame( home_url( '/?p=' . $this->post_id ) . '&utm_source=facebook&utm_campaign=Micr%C3%B3fono', $out );
	}

	public function test_shortlink_has_no_utm(): void {
		$post = get_post( $this->post_id );
		$out  = $this->templates->render( '{shortlink}', $post, array(), null, $this->utm_channel() );
		$this->assertStringNotContainsString( 'utm_', $out );
	}

	public function test_context_values_replace_saved_ones(): void {
		$post = get_post( $this->post_id );
		$tag  = self::factory()->tag->create( array( 'name' => 'Nueva' ) );
		$cat  = self::factory()->category->create( array( 'name' => 'Deportes' ) );
		update_post_meta( $this->post_id, '_voceador_message_fb', 'Guardado' );
		update_option( 'date_format', 'Y-m-d' );

		$ctx = new PostContext(
			'Otro título',
			'Otro extracto',
			null,
			'Otro mensaje',
			null,
			'https://ejemplo.test/nuevo/',
			'2030-01-02 03:04:05',
			null,
			null,
			array(
				'category' => array( $cat ),
				'post_tag' => array( $tag ),
			)
		);

		$tpl = '{title}|{excerpt}|{social_message}|{category}|{categories}|{tags_hashtags}|{permalink}|{date}';
		$this->assertSame(
			'Otro título|Otro extracto|Otro mensaje|Deportes|Deportes|#Nueva|https://ejemplo.test/nuevo/|2030-01-02',
			$this->templates->render( $tpl, $post, array(), $ctx )
		);

		$no_excerpt = new PostContext( null, '', 'uno dos tres' );
		$no_post    = get_post( self::factory()->post->create( array( 'post_excerpt' => '' ) ) );
		$this->assertSame( 'uno dos tres', $this->templates->render( '{excerpt}', $no_post, array(), $no_excerpt ) );
	}

	public function test_channel_placeholders_only_resolve_with_channel(): void {
		$post = get_post( $this->post_id );
		$this->assertSame( '{channel_alias}', $this->templates->render( '{channel_alias}', $post ) );
		$this->assertSame( 'Micrófono facebook_page', $this->templates->render( '{channel_alias} {channel_type}', $post, array(), null, $this->utm_channel() ) );
	}

	public function test_filters_apply_and_truncation_is_detectable(): void {
		$post    = get_post( $this->post_id );
		$channel = $this->channel(
			array(
				'templates' => array(
					'caption'    => 'Una frase bastante larga para recortar',
					'max_length' => 20,
				),
			)
		);
		add_filter( 'voceador_caption', static fn( string $text ) => $text . ' extra' );

		$raw = $this->templates->raw_caption( $channel, $post );
		$this->assertSame( 'Una frase bastante larga para recortar extra', $raw );
		$this->assertTrue( $this->templates->was_truncated( $channel, $raw ) );
		$this->assertStringEndsWith( '…', $this->templates->caption( $channel, $post ) );
		$this->assertFalse( $this->templates->was_truncated( $this->channel(), $raw ) );
	}

	public function test_utm_values_are_encoded_once_even_with_special_characters(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$channel = new Channel(
			array(
				'id'       => 1,
				'type'     => 'facebook_page',
				'alias'    => 'Radio&TV+',
				'settings' => array( 'templates' => array( 'utm' => 'utm_source=facebook&utm_campaign={channel_alias}' ) ),
			)
		);
		$post    = get_post( $this->post_id );
		$this->assertSame( get_permalink( $post ) . '?utm_source=facebook&utm_campaign=Radio%26TV%2B', $this->templates->render( '{permalink}', $post, array(), null, $channel ) );
	}

	public function test_placeholders_lists_translated_descriptions(): void {
		$list = Templates::placeholders();
		$this->assertArrayHasKey( 'tags_hashtags', $list );
		$this->assertArrayHasKey( 'channel_alias', $list );
		$this->assertSame( 'Autor', $list['author'] );
	}
}
