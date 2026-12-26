<?php
/**
 * Failure of an AI SEO operation.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Carries a machine readable code (used by REST, MCP and the chat) and an HTTP status.
 */
final class AiError extends \RuntimeException {

	public function __construct( public readonly string $error_code, string $message, public readonly int $status = 400 ) {
		parent::__construct( $message );
	}
}
