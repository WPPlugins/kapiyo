<?php
/**
 * The plugin's full-screen page template. The theme header, menu and footer are not loaded;
 * only the page content (registration form or door check-in) is shown.
 *
 * A theme can override it with kapiyo/canvas.php.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpeg_override = locate_template( 'kapiyo/canvas.php' );
if ( $wpeg_override ) {
	include $wpeg_override;
	return;
}

$wpeg_type = wpeg_current_screen_type();
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'wpeg-canvas wpeg-canvas--' . $wpeg_type ); ?> style="<?php echo esc_attr( wpeg_css_vars() ); ?>">
<?php wp_body_open(); ?>
<main class="wpeg-canvas__main">
	<?php
	while ( have_posts() ) {
		the_post();
		the_content();
	}
	?>
	<?php if ( 'register' === $wpeg_type ) : ?>
		<footer class="wpeg-canvas__foot">
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></a>
		</footer>
	<?php endif; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
