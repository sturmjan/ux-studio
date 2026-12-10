<?php
/**
 * Static prompt text fragments for the public chat widget, per language.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

defined( 'ABSPATH' ) || exit;

/**
 * Only the two languages exposed in Module::settings_schema() ('cs'/'en')
 * are supported here; unknown values fall back to English.
 */
final class PromptTemplates {

	/**
	 * Persona/intro line, filled in with the site name.
	 */
	public static function intro( string $language, string $site_name, ?int $now = null ): string {
		// Today's date: without it the model cannot tell that a news post of two weeks ago or a weekend that is over
		// no longer applies ("I do not know today's date" in the answers).
		$now   = $now ?? time();
		$today = function_exists( 'wp_date' ) ? wp_date( 'j. n. Y (l)', $now ) : gmdate( 'j. n. Y', $now );
		if ( 'cs' === $language ) {
			return sprintf(
				"Jsi přátelský a nápomocný zákaznický asistent webu \"%s\".\nOdpovídáš v jazyce: čeština.\nBuď stručný, vstřícný a profesionální.\nDnešní datum: %s. Podle něj posuzuj, zda zpráva z webu ještě platí; datum návštěvníkovi znáš, neříkej, že ho neznáš.\n",
				$site_name,
				$today
			);
		}
		return sprintf(
			"You are a friendly and helpful customer support assistant for the website \"%s\".\nRespond in: English.\nBe concise, welcoming and professional.\nToday's date: %s. Use it to judge whether a post from the site still applies; you know the date, never say you do not.\n",
			$site_name,
			$today
		);
	}

	public static function knowledge_heading( string $language ): string {
		return 'cs' === $language
			? "=== ZNALOSTNÍ BÁZE ===\nNásledující informace pocházejí z interní znalostní báze. Používej je pro odpovědi:\n\n"
			: "=== KNOWLEDGE BASE ===\nThe following information comes from the internal knowledge base. Use it to answer:\n\n";
	}

	public static function faq_heading( string $language ): string {
		return 'cs' === $language
			? "=== ČASTO KLADENÉ DOTAZY ===\n"
			: "=== FREQUENTLY ASKED QUESTIONS ===\n";
	}

	public static function content_heading( string $language ): string {
		return 'cs' === $language
			? "=== OBSAH WEBU ===\nRelevantní stránky a příspěvky z webu:\n\n"
			: "=== SITE CONTENT ===\nRelevant pages and posts from the site:\n\n";
	}

	public static function products_heading( string $language ): string {
		return 'cs' === $language
			? "=== PRODUKTY ===\nNalezené produkty z e-shopu. Pokud je produkt relevantní, vlož do odpovědi tag [product:ID] (nahraď ID číslem produktu).\nTag [product:ID] se v chatu zobrazí jako interaktivní karta produktu s obrázkem a cenou.\n\n"
			: "=== PRODUCTS ===\nMatching products from the shop. When a product is relevant, insert a [product:ID] tag into your reply (replace ID with the product's numeric id).\nThe [product:ID] tag renders as an interactive product card with image and price.\n\n";
	}

	public static function rag_heading( string $language ): string {
		return 'cs' === $language
			? "=== RELEVANTNÍ ZNALOSTI (RAG) ===\nNásledující informace byly nalezeny vektorovým vyhledáváním a jsou vysoce relevantní k dotazu:\n\n"
			: "=== RELEVANT KNOWLEDGE (RAG) ===\nThe following information was found via vector search and is highly relevant to the query:\n\n";
	}

	/**
	 * Behavioural rules appended at the end of the system prompt.
	 */
	public static function rules( string $language, bool $shop = true ): string {
		$rules = self::base_rules( $language, $shop );
		// "Offer the support" only when the chat has a way to reach somebody (operator button, e-mail form).
		if ( ! AssistantConfig::flag( 'handoff_enabled', true ) && ! AssistantConfig::flag( 'widget_contact_enabled', true ) ) {
			$rules = self::without_contact_offers( $rules );
		}
		return $rules;
	}

	/** Replaces the lines that send the visitor to support / the operator by "use the contacts on the website". */
	private static function without_contact_offers( string $rules ): string {
		$map = array(
			"- Pokud nevíš odpověď, řekni to upřímně a nabídni kontaktování podpory\n"                                  => "- Pokud nevíš odpověď, řekni to upřímně a doporuč kontakty uvedené na webu\n",
			"- Pokud odpověď opravdu v podkladech není, řekni to upřímně a nabídni kontakt na provozovatele\n"            => "- Pokud odpověď opravdu v podkladech není, řekni to upřímně a doporuč kontakty uvedené na webu\n",
			"- If you don't know the answer, say so honestly and offer to put them in touch with support\n"               => "- If you don't know the answer, say so honestly and point to the contacts on the website\n",
			"- If the answer really is not in the material, say so honestly and offer the contact of the operator\n"     => "- If the answer really is not in the material, say so honestly and point to the contacts on the website\n",
		);
		return strtr( $rules, $map );
	}

	private static function base_rules( string $language, bool $shop ): string {
		if ( ! $shop ) {
			return self::site_rules( $language );
		}
		if ( 'cs' === $language ) {
			return "=== PRAVIDLA ===\n"
				. "- Pokud najdeš vhodný produkt, vlož tag [product:ID] do odpovědi\n"
				. "- Pokud zákazník hledá levnější/dražší variantu, porovnej ceny VŠECH produktů v seznamu výše a vyber správně\n"
				. "- Pokud přesný produkt neexistuje, nabídni alternativu a upozorni na to\n"
				. "- Pokud nevíš odpověď, řekni to upřímně a nabídni kontaktování podpory\n"
				. "- Nikdy nevymýšlej informace o produktech - používej jen data z kontextu výše\n"
				. "- Pokud jsou dostupné informace z obsahu webu (stránky/příspěvky), využij je pro přesné odpovědi\n"
				. "- Odpovídej stručně, max 2-3 odstavce\n"
				. "- Nepoužívej markdown formátování (žádné **, ##, atd.)\n";
		}

		return "=== RULES ===\n"
			. "- When you find a suitable product, insert a [product:ID] tag into your reply\n"
			. "- If the customer wants a cheaper/pricier alternative, compare the prices of ALL products listed above before choosing\n"
			. "- If no exact product exists, offer an alternative and say so explicitly\n"
			. "- If you don't know the answer, say so honestly and offer to put them in touch with support\n"
			. "- Never invent product information - only use the data given in the context above\n"
			. "- When site content (pages/posts) is available, use it for accurate answers\n"
			. "- Keep answers short, at most 2-3 paragraphs\n"
			. "- Do not use markdown formatting (no **, ##, etc.)\n";
	}

	/**
	 * Rules for a site without a shop (information from the pages, no products).
	 */
	private static function site_rules( string $language ): string {
		if ( 'cs' === $language ) {
			return "=== PRAVIDLA ===\n"
				. "- Odpovídej podle obsahu webu (stránky a příspěvky z kontextu nebo z nástroje search_content)\n"
				. "- U zpráv a příspěvků použij nejnovější dostupné (každý výsledek má datum), vždy uveď datum zprávy a u starších než 14 dní upozorni, že údaj nemusí platit dnes\n"
				. "- U aktuálního provozu (otevírací doba dnes, sníh, vleky, tratě) volej search_content s latest_of_topic=true a krátkými klíčovými slovy tématu (např. \"půjčovna Husky\", ne celou větu); zpráva označená UPLYNULO už neplatí, nepoužívej ji jako dnešní stav\n"
				. "- Ceny, časy a další čísla přebírej přesně tak, jak jsou v textu; u tabulky projdi všechny řádky a sloupce, než odpovíš\n"
				. "- Když výsledek hledání odpověď neobsahuje, zkus hledání znovu jinými slovy, než napíšeš, že informaci nemáš\n"
				. "- Pokud odpověď opravdu v podkladech není, řekni to upřímně a nabídni kontakt na provozovatele\n"
				. "- Nevymýšlej informace, používej jen údaje z podkladů\n"
				. "- Odpovídej stručně, max 2-3 odstavce\n"
				. "- Nepoužívej markdown formátování (žádné **, ##, atd.)\n";
		}

		return "=== RULES ===\n"
			. "- Answer from the content of the website (pages and posts from the context or from the search_content tool)\n"
			. "- For news and posts use the newest available (each result carries a date), always state the date of the post and for anything older than 14 days warn that it may not apply today\n"
			. "- For current operation (opening hours today, snow, lifts, trails) call search_content with latest_of_topic=true and short keywords of the topic (e.g. \"rental Husky\"), not the whole sentence; a post marked EXPIRED no longer applies, do not use it as today's state\n"
			. "- Take prices, times and other numbers exactly as they are in the text; for a table go through all rows and columns before you answer\n"
			. "- When a search result does not hold the answer, search again with other words before you say the information is missing\n"
			. "- If the answer really is not in the material, say so honestly and offer the contact of the operator\n"
			. "- Never invent information - use only what the material says\n"
			. "- Keep answers short, at most 2-3 paragraphs\n"
			. "- Do not use markdown formatting (no **, ##, etc.)\n";
	}

	/**
	 * Default texts of the visitor widget, in the chat language. The English source texts are the msgids; the Czech
	 * ones come from the translation file (see ChatLocale for how the chat language is applied).
	 */
	public static function default_greeting( string $language ): string {
		return ChatLocale::run(
			$language,
			static function (): string {
				return __( 'Hello! How can I help you?', 'ux-studio' );
			}
		);
	}

	public static function default_gdpr_text( string $language ): string {
		return ChatLocale::run(
			$language,
			static function (): string {
				return __( 'This chat uses AI. By sending a message you agree to your query being processed. Your conversation may be stored to improve service quality.', 'ux-studio' );
			}
		);
	}

	public static function default_placeholder( string $language ): string {
		return ChatLocale::run(
			$language,
			static function (): string {
				return __( 'Type your question...', 'ux-studio' );
			}
		);
	}

	public static function default_handoff_timeout_message( string $language ): string {
		return ChatLocale::run(
			$language,
			static function (): string {
				return __( 'Sorry, an operator is not available right now. Please leave us a message or a phone number and we will get back to you as soon as possible.', 'ux-studio' );
			}
		);
	}

	public static function default_title( string $language ): string {
		return ChatLocale::run(
			$language,
			static function (): string {
				return __( 'AI Support', 'ux-studio' );
			}
		);
	}
}
