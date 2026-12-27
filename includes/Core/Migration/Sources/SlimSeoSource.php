<?php
/**
 * Migration into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Seo\Compat\Foreign\SlimSeo;

defined( 'ABSPATH' ) || exit;

final class SlimSeoSource extends AbstractSeoSource {

	public function plugin_slugs(): array {
		return array( 'slim-seo', 'slim-seo-pro' );
	}

	protected function option_names(): array {
		return array();
	}

	protected function flavor(): string {
		return SlimSeo::id();
	}

	protected function prefix( string $type ): string {
		return '_todo_';
	}

	protected function build_sections(): array {
		return array();
	}

	protected function object_patch( string $type, int $id, array $meta ): array {
		return array();
	}

	protected function parts(): array {
		return array();
	}

	protected function count_redirects(): int {
		return 0;
	}

	protected function read_redirects( int $after, int $limit ): array {
		return array();
	}

	protected function indexnow_key(): string {
		return '';
	}

	protected function plugin_findings(): array {
		return array();
	}
}
