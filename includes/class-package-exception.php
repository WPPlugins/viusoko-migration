<?php
/**
 * Package exception.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown for corrupt, unsafe or unsupported packages. The message is safe to show to users.
 */
class Package_Exception extends \RuntimeException {

	/** @var string Suggested user action. */
	public $hint = '';

	/**
	 * Constructor.
	 *
	 * @param string $message Message.
	 * @param string $hint    Hint.
	 */
	public function __construct( $message, $hint = '' ) {
		parent::__construct( $message );
		$this->hint = $hint;
	}
}
