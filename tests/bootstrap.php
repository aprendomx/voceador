<?php
/**
 * Arranque de PHPUnit: carga la suite de tests de WordPress y el plugin.
 *
 * @package Voceador
 */

$voceador_root = dirname( __DIR__ );

require_once $voceador_root . '/vendor/autoload.php';

if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $voceador_root . '/vendor/yoast/phpunit-polyfills' );
}

$voceador_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $voceador_tests_dir ) {
	$voceador_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $voceador_tests_dir . '/includes/functions.php' ) ) {
	echo "No se encontró la suite de tests de WordPress en {$voceador_tests_dir}. Ejecuta los tests con `npm run test`." . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

require_once $voceador_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $voceador_root ): void {
		require $voceador_root . '/voceador.php';
		require $voceador_root . '/tests/phpunit/Fixtures/FakeAdapter.php';
		require $voceador_root . '/tests/phpunit/Fixtures/GraphResponses.php';

		// El Trigger global no debe reaccionar en los tests: cada test que lo necesite
		// registra su propia instancia. Se desengancha antes de que el harness tome la
		// instantánea de hooks, así la restauración entre tests no lo vuelve a añadir.
		add_action(
			'plugins_loaded',
			static function (): void {
				$plugin  = \Voceador\Plugin::boot();
				$trigger = $plugin->get( \Voceador\Trigger::class );
				remove_action( 'transition_post_status', array( $trigger, 'on_transition' ), 20 );
				remove_action( 'wp_after_insert_post', array( $trigger, 'on_after_insert' ), 20 );
				remove_action( 'shutdown', array( $trigger, 'flush_pending' ) );
				// Las rutas REST las registra cada test que las necesita.
				remove_action( 'rest_api_init', array( $plugin->get( \Voceador\Rest\PostsController::class ), 'register_routes' ) );
				// Las metas del editor las registra cada test que las necesita.
				remove_action( 'init', array( $plugin->get( \Voceador\EditorIntegration::class ), 'register_meta' ), 20 );
				remove_action( 'enqueue_block_editor_assets', array( $plugin->get( \Voceador\EditorIntegration::class ), 'enqueue_block_assets' ) );
				remove_action( 'add_meta_boxes', array( $plugin->get( \Voceador\EditorIntegration::class ), 'add_meta_box' ), 10 );
				remove_action( 'save_post', array( $plugin->get( \Voceador\EditorIntegration::class ), 'save_meta_box' ) );
				remove_action( 'admin_enqueue_scripts', array( $plugin->get( \Voceador\EditorIntegration::class ), 'enqueue_classic_assets' ) );
			},
			20
		);
	}
);

require $voceador_tests_dir . '/includes/bootstrap.php';
