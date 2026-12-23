<?php
/**
 * The HTML vocabulary produced by StageBridge admin screens.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

defined( 'ABSPATH' ) || exit;

/** Shared output filter; helpers still escape their individual values. */
final class Markup {

	/**
	 * Tags and attributes used by the screens, previews, rows and progress helpers.
	 *
	 * KSES matches attribute names in lowercase, including SVG viewBox.
	 * WordPress expands data-* to the data attributes used by the coordinator.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		return array(
			'a'        => array(
				'class'        => true,
				'href'         => true,
				'target'       => true,
				'rel'          => true,
				'aria-current' => true,
			),
			'span'     => array(
				'class'                       => true,
				'aria-hidden'                 => true,
				'role'                        => true,
				'aria-live'                   => true,
				// The marker that tells admin.js the background check runs, see HomeScreen::ready().
				'hidden'                      => true,
				'data-stagebridge-background' => true,
				'data-pair'                   => true,
				'data-signal'                 => true,
				'data-state'                  => true,
				'data-retry'                  => true,
				'data-job'                    => true,
			),
			'strong'   => array(
				'class'       => true,
				'aria-hidden' => true,
			),
			'em'       => array(),
			'p'        => array(
				'aria-live'                         => true,
				'class'                             => true,
				'id'                                => true,
				'role'                              => true,
				'hidden'                            => true,
				'data-stagebridge-background-moved' => true,
			),
			'div'      => array(
				'class'           => true,
				'id'              => true,
				'role'            => true,
				'aria-hidden'     => true,
				'aria-live'       => true,
				'aria-modal'      => true,
				'aria-labelledby' => true,
				'tabindex'        => true,
				'hidden'          => true,
				'data-*'          => true,
			),
			'ul'       => array(
				'class'  => true,
				'hidden' => true,
			),
			'ol'       => array(
				'class'      => true,
				'id'         => true,
				'aria-label' => true,
				'hidden'     => true,
			),
			'li'       => array(
				'class' => true,
				'title' => true,
			),
			'button'   => array(
				'type'          => true,
				'class'         => true,
				'id'            => true,
				'data-*'        => true,
				'aria-expanded' => true,
				'aria-controls' => true,
				'aria-busy'     => true,
				'hidden'        => true,
				'disabled'      => true,
			),
			'i'        => array(),
			'iframe'   => array(
				'class'          => true,
				'src'            => true,
				'data-src'       => true,
				'title'          => true,
				'loading'        => true,
				'sandbox'        => true,
				'referrerpolicy' => true,
				'tabindex'       => true,
				'scrolling'      => true,
			),
			'section'  => array(
				'class'           => true,
				'aria-labelledby' => true,
			),
			'header'   => array( 'class' => true ),
			'nav'      => array(
				'class'      => true,
				'aria-label' => true,
			),
			'h1'       => array( 'class' => true ),
			'h2'       => array(
				'class' => true,
				'id'    => true,
			),
			'h3'       => array(
				'class' => true,
				'id'    => true,
			),
			'details'  => array(
				'class'  => true,
				'data-*' => true,
			),
			'summary'  => array(),
			'form'     => array(
				'id'           => true,
				'class'        => true,
				'novalidate'   => true,
				'autocomplete' => true,
				'hidden'       => true,
				'data-*'       => true,
			),
			'fieldset' => array(
				'class'  => true,
				'data-*' => true,
			),
			'legend'   => array(
				'class' => true,
				'id'    => true,
			),
			'label'    => array(
				'class' => true,
				'for'   => true,
			),
			'input'    => array(
				'class'            => true,
				'type'             => true,
				'id'               => true,
				'name'             => true,
				'value'            => true,
				'checked'          => true,
				'disabled'         => true,
				'role'             => true,
				'data-*'           => true,
				'autocomplete'     => true,
				'spellcheck'       => true,
				'aria-describedby' => true,
				'maxlength'        => true,
				'min'              => true,
				'max'              => true,
			),
			'progress' => array(
				'id'    => true,
				'class' => true,
				'max'   => true,
			),
			'svg'      => array(
				'class'       => true,
				'width'       => true,
				'height'      => true,
				'viewbox'     => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'path'     => array(
				'class' => true,
				'd'     => true,
			),
		);
	}
}
