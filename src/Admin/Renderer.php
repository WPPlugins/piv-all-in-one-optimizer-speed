<?php
namespace Lumen\Admin;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Generates the settings page HTML from the schema. Style: sidebar navigation and a white settings card.
 */
final class Renderer {

	private const TONES = [ 'peach', 'mint', 'sky', 'lavender', 'butter', 'blush', 'sage' ];

	public static function page( array $tabs, string $active ): void {
		?>
		<hr class="wp-header-end" hidden>
		<div class="lmn" data-active="<?php echo esc_attr( $active ); ?>">
			<aside class="lmn-side">
				<div class="lmn-brand">
					<span class="lmn-logo" aria-hidden="true"><?php echo Icons::get( 'zap', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="lmn-name">All-in-One Optimizer</span>
				</div>
				<div class="lmn-version">
					<?php
					/* translators: %s: plugin version number */
					echo esc_html( sprintf( __( 'version %s', 'piv-all-in-one-optimizer-speed' ), defined( 'LUMEN_VERSION' ) ? LUMEN_VERSION : '' ) );
					?>
				</div>
				<nav class="lmn-nav" role="tablist" aria-orientation="vertical" aria-label="<?php esc_attr_e( 'Settings sections', 'piv-all-in-one-optimizer-speed' ); ?>">
					<?php foreach ( $tabs as $id => $tab ) : ?>
						<button type="button" role="tab" class="lmn-pill" id="lmn-tab-<?php echo esc_attr( $id ); ?>" data-tab="<?php echo esc_attr( $id ); ?>" aria-controls="lmn-panel-<?php echo esc_attr( $id ); ?>" tabindex="<?php echo $id === $active ? '0' : '-1'; ?>" aria-selected="<?php echo $id === $active ? 'true' : 'false'; ?>">
							<?php echo Icons::get( $tab['icon'], 18 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
							<span><?php echo esc_html( $tab['label'] ); ?></span>
						</button>
					<?php endforeach; ?>
				</nav>
				<div class="lmn-side-actions">
					<button type="button" class="lmn-btn lmn-btn-small lmn-one-click" data-action="one_click"><?php esc_html_e( 'One-click optimization', 'piv-all-in-one-optimizer-speed' ); ?></button>
					<button type="button" class="lmn-btn lmn-btn-primary lmn-btn-small lmn-purge-all" data-action="purge_all"><?php esc_html_e( 'Purge all cache', 'piv-all-in-one-optimizer-speed' ); ?></button>
					<button type="button" class="lmn-btn lmn-btn-small lmn-disable-all" data-action="disable_all"><?php esc_html_e( 'Disable all optimization', 'piv-all-in-one-optimizer-speed' ); ?></button>
				</div>
			</aside>

			<main class="lmn-main">
				<?php foreach ( $tabs as $id => $tab ) : ?>
					<?php self::panel( $tab, $id === $active ); ?>
				<?php endforeach; ?>
			</main>

			<div class="lmn-toast" role="status" aria-live="polite"></div>
		</div>
		<?php
	}

	private static function panel( array $tab, bool $active ): void {
		$values = Options::tab( $tab['id'] );
		$cycle  = self::cycle( $tab['tone'] );
		?>
		<section class="lmn-panel" id="lmn-panel-<?php echo esc_attr( $tab['id'] ); ?>" data-panel="<?php echo esc_attr( $tab['id'] ); ?>" data-tone="<?php echo esc_attr( $tab['tone'] ); ?>" role="tabpanel" aria-labelledby="lmn-tab-<?php echo esc_attr( $tab['id'] ); ?>" <?php echo $active ? '' : 'hidden'; ?>>
			<div class="lmn-hero">
				<h1><?php echo Icons::get( $tab['icon'], 22 ); // phpcs:ignore WordPress.Security.EscapeOutput ?><span><?php echo esc_html( $tab['title'] ); ?></span></h1>
				<p><?php echo esc_html( $tab['lead'] ); ?></p>
			</div>

			<div class="lmn-grid">
				<?php self::sections( $tab['sections'], $cycle, $values ); ?>
			</div>

			<?php if ( self::has_inputs( $tab ) ) : ?>
			<div class="lmn-savebar">
				<div class="lmn-savebar-inner">
					<span class="lmn-dirty" hidden><?php esc_html_e( 'You have unsaved changes', 'piv-all-in-one-optimizer-speed' ); ?></span>
					<button type="button" class="lmn-btn lmn-btn-primary" data-save="<?php echo esc_attr( $tab['id'] ); ?>"><?php esc_html_e( 'Save changes', 'piv-all-in-one-optimizer-speed' ); ?></button>
				</div>
			</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Prints the cards of a tab. A section with an "under" key (the id of another section of the same tab) is
	 * stacked in one column directly below that section instead of taking its own place in the grid row.
	 */
	private static function sections( array $sections, array $cycle, array $values ): void {
		$ids       = array_column( $sections, 'id' );
		$followers = [];
		foreach ( $sections as $i => $section ) {
			if ( ! empty( $section['under'] ) && in_array( $section['under'], $ids, true ) ) {
				$followers[ $section['under'] ][ $i ] = $section;
			}
		}
		foreach ( $sections as $i => $section ) {
			if ( ! empty( $section['under'] ) && in_array( $section['under'], $ids, true ) ) {
				continue;
			}
			if ( empty( $followers[ $section['id'] ] ) ) {
				self::card( $section, $cycle[ $i % count( $cycle ) ], $values, false );
				continue;
			}
			echo '<div class="lmn-stack" data-w="' . (int) $section['w'] . '">';
			self::card( $section, $cycle[ $i % count( $cycle ) ], $values, true );
			foreach ( $followers[ $section['id'] ] as $j => $follower ) {
				self::card( $follower, $cycle[ $j % count( $cycle ) ], $values, true );
			}
			echo '</div>';
		}
	}

	private static function card( array $section, string $fallback_tone, array $values, bool $stacked ): void {
		$tone = $section['tone'] ?? $fallback_tone;
		?>
		<article class="lmn-card"<?php echo $stacked ? '' : ' data-w="' . (int) $section['w'] . '"'; // phpcs:ignore WordPress.Security.EscapeOutput ?> data-tone="<?php echo esc_attr( $tone ); ?>">
			<header class="lmn-card-head">
				<h2><?php echo esc_html( $section['title'] ); ?></h2>
				<?php if ( ! empty( $section['desc'] ) ) : ?>
					<p><?php echo esc_html( $section['desc'] ); ?></p>
				<?php endif; ?>
			</header>
			<div class="lmn-fields">
				<?php foreach ( $section['fields'] as $field ) : ?>
					<?php self::field( $field, $values ); ?>
				<?php endforeach; ?>
			</div>
		</article>
		<?php
	}

	/** True if the tab contains editable fields (not only actions and info blocks). */
	private static function has_inputs( array $tab ): bool {
		foreach ( $tab['sections'] as $section ) {
			foreach ( $section['fields'] as $field ) {
				if ( ! in_array( $field['type'], [ 'action', 'info' ], true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function cycle( string $tone ): array {
		$rest = array_values( array_diff( self::TONES, [ $tone ] ) );
		return array_merge( [ $tone ], $rest );
	}

	/* ---------- Fields ---------- */

	private static function field( array $f, array $values ): void {
		$type  = $f['type'];
		$key   = $f['key'];
		$value = array_key_exists( $key, $values ) ? $values[ $key ] : null;
		$stack = in_array( $type, [ 'lines', 'repeater', 'checklist', 'sizes', 'code', 'info' ], true );
		$show  = ! empty( $f['show_if'] ) ? ' data-show-if="' . esc_attr( wp_json_encode( $f['show_if'] ) ) . '"' : '';
		$id    = 'lmn-f-' . $key;
		?>
		<div class="lmn-row<?php echo $stack ? ' lmn-row--stack' : ''; ?>" data-key="<?php echo esc_attr( $key ); ?>" data-type="<?php echo esc_attr( $type ); ?>"<?php echo $show; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<div class="lmn-row-label">
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $f['label'] ); ?></label>
				<?php if ( ! empty( $f['stat'] ) ) : ?>
					<span class="lmn-stat" data-stat="<?php echo esc_attr( $key ); ?>" hidden></span>
				<?php endif; ?>
				<?php if ( ! empty( $f['help'] ) ) : ?>
					<p class="lmn-help-text"><?php echo esc_html( $f['help'] ); ?></p>
				<?php endif; ?>
			</div>
			<div class="lmn-row-control">
				<?php
				switch ( $type ) {
					case 'toggle':
						self::switch_control( $id, ! empty( $value ) );
						break;
					case 'select':
						self::select( $id, $f['options'], $value === null ? (string) array_key_first( $f['options'] ) : (string) $value );
						break;
					case 'text':
						printf( '<input type="text" id="%s" class="lmn-input" data-input value="%s" placeholder="%s" autocomplete="off">', esc_attr( $id ), esc_attr( (string) $value ), esc_attr( $f['placeholder'] ?? '' ) );
						break;
					case 'lines':
						printf( '<textarea id="%s" class="lmn-input lmn-mono" data-input rows="5" placeholder="%s" spellcheck="false">%s</textarea>', esc_attr( $id ), esc_attr( $f['placeholder'] ?? '' ), esc_textarea( implode( "\n", (array) $value ) ) );
						break;
					case 'number':
						printf( '<input type="number" id="%s" class="lmn-input lmn-number" data-input min="%d" max="%d" value="%s">', esc_attr( $id ), (int) ( $f['min'] ?? 0 ), (int) ( $f['max'] ?? 99999 ), esc_attr( (string) ( $value ?? $f['default'] ?? 0 ) ) );
						break;
					case 'info':
						echo '<ul class="lmn-info">';
						foreach ( $f['items'] as $item ) {
							$state = $item['ok'] === true ? 'ok' : ( $item['ok'] === false ? 'warn' : 'note' );
							echo '<li class="lmn-info-' . esc_attr( $state ) . '">' . Icons::get( $state === 'ok' ? 'check' : 'help', 16 ) . '<span>' . esc_html( $item['text'] ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
						}
						echo '</ul>';
						break;
					case 'code':
						printf( '<textarea id="%s" class="lmn-input lmn-mono" data-input rows="9" placeholder="%s" spellcheck="false">%s</textarea>', esc_attr( $id ), esc_attr( $f['placeholder'] ?? '' ), esc_textarea( (string) $value ) );
						break;
					case 'repeater':
						self::repeater( $f, is_array( $value ) ? $value : [] );
						break;
					case 'checklist':
						self::checklist( $f, is_array( $value ) ? $value : [] );
						break;
					case 'sizes':
						self::sizes( $f, is_array( $value ) ? $value : null );
						break;
					case 'action':
						self::action( $f );
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	private static function switch_control( string $id, bool $on, string $attr = 'data-input' ): void {
		printf( '<label class="lmn-switch"><input type="checkbox" id="%s" %s %s><span aria-hidden="true"></span></label>', esc_attr( $id ), $attr, checked( $on, true, false ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private static function select( string $id, array $options, string $current, string $attr = 'data-input' ): void {
		printf( '<select id="%s" class="lmn-select" %s>', esc_attr( $id ), $attr ); // phpcs:ignore WordPress.Security.EscapeOutput
		foreach ( $options as $val => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $val ), selected( (string) $val, $current, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	private static function repeater( array $f, array $rows ): void {
		$has_adv = (bool) array_filter( $f['columns'], static fn( $c ) => ! empty( $c['advanced'] ) );
		?>
		<div class="lmn-repeater" id="lmn-f-<?php echo esc_attr( $f['key'] ); ?>" data-input data-repeater>
			<div class="lmn-rep-rows">
				<?php foreach ( $rows as $row ) : ?>
					<?php self::rep_row( $f, $row, $has_adv ); ?>
				<?php endforeach; ?>
			</div>
			<template class="lmn-rep-tpl"><?php self::rep_row( $f, [], $has_adv, true ); ?></template>
			<button type="button" class="lmn-btn lmn-btn-ghost" data-rep-add><?php echo Icons::get( 'plus', 16 ); // phpcs:ignore ?><span><?php echo esc_html( $f['add'] ?? __( 'Add', 'piv-all-in-one-optimizer-speed' ) ); ?></span></button>
		</div>
		<?php
	}

	private static function rep_row( array $f, array $row, bool $has_adv, bool $blank = false ): void {
		?>
		<div class="lmn-rep-row" data-rep-row>
			<div class="lmn-rep-cells">
				<?php foreach ( $f['columns'] as $col ) : ?>
					<?php if ( empty( $col['advanced'] ) ) : ?>
						<?php self::cell( $col, $row, $blank ); ?>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<div class="lmn-rep-tools">
				<?php if ( $has_adv ) : ?>
					<button type="button" class="lmn-icon-btn" data-rep-gear aria-label="<?php esc_attr_e( 'Advanced settings', 'piv-all-in-one-optimizer-speed' ); ?>" aria-expanded="false"><?php echo Icons::get( 'gear', 18 ); // phpcs:ignore ?></button>
				<?php endif; ?>
				<button type="button" class="lmn-icon-btn lmn-danger" data-rep-remove aria-label="<?php esc_attr_e( 'Remove', 'piv-all-in-one-optimizer-speed' ); ?>"><?php echo Icons::get( 'trash', 18 ); // phpcs:ignore ?></button>
			</div>
			<?php if ( $has_adv ) : ?>
				<div class="lmn-rep-adv" hidden>
					<?php foreach ( $f['columns'] as $col ) : ?>
						<?php if ( ! empty( $col['advanced'] ) ) : ?>
							<?php self::cell( $col, $row, $blank ); ?>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function cell( array $col, array $row, bool $blank ): void {
		$name  = $col['name'];
		$value = array_key_exists( $name, $row ) ? $row[ $name ] : ( $col['default'] ?? ( $col['type'] === 'toggle' ? false : '' ) );
		$attr  = 'data-col="' . esc_attr( $name ) . '"';
		echo '<label class="lmn-cell' . ( ! empty( $col['wide'] ) ? ' lmn-cell--wide' : '' ) . '">';
		if ( $col['type'] === 'toggle' ) {
			echo '<span class="lmn-cell-inline">';
			self::switch_control( '', ! empty( $value ), $attr );
			echo '<span>' . esc_html( $col['label'] ) . '</span></span>';
		} else {
			echo '<span class="lmn-cell-label">' . esc_html( $col['label'] ) . '</span>';
			if ( $col['type'] === 'select' ) {
				self::select( '', $col['options'], (string) $value, $attr );
			} else {
				printf( '<input type="text" class="lmn-input" %s value="%s" placeholder="%s" autocomplete="off">', $attr, esc_attr( (string) $value ), esc_attr( $col['placeholder'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		echo '</label>';
	}

	private static function checklist( array $f, array $selected ): void {
		$flip = array_flip( $selected );
		echo '<div class="lmn-checklist" id="lmn-f-' . esc_attr( $f['key'] ) . '" data-input data-checklist>';
		foreach ( $f['groups'] as $group ) {
			$count = count( array_filter( $group['items'], static fn( $i ) => isset( $flip[ $i['id'] ] ) ) );
			echo '<details class="lmn-acc"><summary><span>' . esc_html( $group['label'] ) . '</span><span class="lmn-acc-count" data-acc-count>' . ( $count ? (int) $count : '' ) . '</span></summary><div class="lmn-checks">';
			foreach ( $group['items'] as $item ) {
				printf(
					'<label class="lmn-check"><input type="checkbox" value="%s"%s><span><strong>%s</strong>%s</span></label>',
					esc_attr( $item['id'] ),
					checked( isset( $flip[ $item['id'] ] ), true, false ), // phpcs:ignore WordPress.Security.EscapeOutput
					esc_html( $item['title'] ),
					$item['summary'] !== '' ? '<small>' . esc_html( $item['summary'] ) . '</small>' : ''
				);
			}
			echo '</div></details>';
		}
		if ( ! $f['groups'] ) {
			echo '<p class="lmn-help-text">' . esc_html__( 'No items available.', 'piv-all-in-one-optimizer-speed' ) . '</p>';
		}
		echo '</div>';
	}

	private static function sizes( array $f, ?array $selected ): void {
		$options  = $f['options'];
		$selected = $selected ?? array_keys( $options ); // nothing saved yet: every size is included by default
		$flip     = array_flip( $selected );
		echo '<div class="lmn-checklist" id="lmn-f-' . esc_attr( $f['key'] ) . '" data-input data-checklist>';
		echo '<div class="lmn-acc-body" style="display:block">';
		foreach ( $options as $value => $label ) {
			printf(
				'<label class="lmn-check"><input type="checkbox" value="%s"%s><span><strong>%s</strong></span></label>',
				esc_attr( (string) $value ),
				checked( isset( $flip[ $value ] ), true, false ), // phpcs:ignore WordPress.Security.EscapeOutput
				esc_html( $label )
			);
		}
		if ( ! $options ) {
			echo '<p class="lmn-help-text">' . esc_html__( 'No items available.', 'piv-all-in-one-optimizer-speed' ) . '</p>';
		}
		echo '</div></div>';
	}

	private static function action( array $f ): void {
		?>
		<div class="lmn-action">
			<?php if ( ! empty( $f['file'] ) ) : ?>
				<input type="file" class="lmn-file" accept=".json,application/json" data-import-file aria-label="<?php echo esc_attr( $f['label'] ); ?>">
			<?php endif; ?>
			<button type="button" class="lmn-btn lmn-btn-ghost" data-action="<?php echo esc_attr( $f['action'] ); ?>"<?php echo ! empty( $f['file'] ) || ! empty( $f['disabled'] ) ? ' disabled' : ''; ?>><?php echo esc_html( $f['button'] ); ?></button>
			<span class="lmn-action-status" data-action-status></span>
			<?php if ( ! empty( $f['preload'] ) ) : ?>
				<div class="lmn-job" data-preload-job hidden>
					<div class="lmn-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100"><span></span></div>
					<span class="lmn-job-text" data-preload-text></span>
				</div>
			<?php endif; ?>
			<?php if ( ! empty( $f['job'] ) ) : ?>
				<div class="lmn-job" data-job hidden>
					<div class="lmn-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100"><span></span></div>
					<span class="lmn-job-text" data-job-text></span>
					<button type="button" class="lmn-btn lmn-btn-ghost lmn-btn-small" data-action="db_cancel"><?php esc_html_e( 'Cancel', 'piv-all-in-one-optimizer-speed' ); ?></button>
				</div>
				<div class="lmn-last" data-last hidden></div>
			<?php endif; ?>
			<?php if ( ! empty( $f['img'] ) ) : ?>
				<div class="lmn-job" data-img-job hidden>
					<div class="lmn-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100"><span></span></div>
					<span class="lmn-job-text" data-img-text></span>
					<button type="button" class="lmn-btn lmn-btn-ghost lmn-btn-small" data-action="img_cancel"><?php esc_html_e( 'Cancel', 'piv-all-in-one-optimizer-speed' ); ?></button>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
