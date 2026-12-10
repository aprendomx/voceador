<?php
/**
 * @package Voceador
 */

use Voceador\PostContext;

class PostContextTest extends WP_UnitTestCase {

	public function test_from_array_sanitizes_and_drops_unknown_taxonomies(): void {
		$ctx = PostContext::from_array(
			array(
				'title'     => "  <b>Hola</b>\n",
				'content'   => '<p>Texto</p><script>alert(1)</script>',
				'channels'  => array( '3', '3', 'x' ),
				'terms'     => array(
					'category'    => array( '5', 'a', 5 ),
					'inexistente' => array( 1 ),
				),
				'post_type' => 'no_existe',
				'date'      => 'mañana',
				'skip'      => 1,
			)
		);

		$this->assertSame( 'Hola', $ctx->title );
		$this->assertSame( '<p>Texto</p>', $ctx->content );
		$this->assertSame( array( 3 ), $ctx->channels );
		$this->assertSame( array( 'category' => array( 5 ) ), $ctx->terms );
		$this->assertNull( $ctx->post_type );
		$this->assertNull( $ctx->date );
		$this->assertTrue( $ctx->skip );
		$this->assertNull( $ctx->message );

		$ok = PostContext::from_array(
			array(
				'post_type' => 'page',
				'date'      => '2026-12-10 08:30:00',
			)
		);
		$this->assertSame( 'page', $ok->post_type );
		$this->assertSame( '2026-12-10 08:30:00', $ok->date );
	}

	public function test_none_has_all_nulls(): void {
		$ctx = PostContext::none();

		foreach ( array( 'title', 'excerpt', 'content', 'message', 'post_type', 'permalink', 'date', 'skip', 'channels', 'terms' ) as $prop ) {
			$this->assertNull( $ctx->$prop, $prop );
		}
	}

	public function test_with_replaces_only_given_fields(): void {
		$ctx  = PostContext::from_array(
			array(
				'title'   => 'Uno',
				'message' => 'Msg',
			)
		);
		$copy = $ctx->with(
			array(
				'permalink' => 'https://example.org/x/',
				'title'     => 'Dos',
			)
		);

		$this->assertSame( 'Dos', $copy->title );
		$this->assertSame( 'Msg', $copy->message );
		$this->assertSame( 'https://example.org/x/', $copy->permalink );
		$this->assertSame( 'Uno', $ctx->title );
		$this->assertNull( $ctx->permalink );
	}
}
