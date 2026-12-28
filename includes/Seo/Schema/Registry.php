<?php
/**
 * Declarative registry of structured data types.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The editor, the validator and the output all read from here.
 *
 * A field is `{ key, label, type, level (required|recommended|optional), to (property path), default, options,
 * item (type of each repeated object), fields (sub-fields of items) }`. A dotted path builds nested objects; their
 * types come from `objects` of the type definition. A nested object is dropped when none of its `needs` keys got
 * a value, so that defaults alone never create an empty offer or review.
 *
 * Field types: text, textarea, url, image, date, datetime, duration, number, select, list (strings), items
 * (repeated objects), notes (list printed as an ItemList).
 */
final class Registry {

	/** LocalBusiness and the subtypes offered in the editor. */
	public const LOCAL_TYPES = array(
		'LocalBusiness',
		'AnimalShelter',
		'AutoRepair',
		'AutoDealer',
		'Bakery',
		'BarOrPub',
		'BeautySalon',
		'CafeOrCoffeeShop',
		'ChildCare',
		'Dentist',
		'Electrician',
		'FinancialService',
		'FoodEstablishment',
		'GolfCourse',
		'HairSalon',
		'HealthClub',
		'Hotel',
		'InsuranceAgency',
		'LegalService',
		'Library',
		'LodgingBusiness',
		'MedicalBusiness',
		'MovingCompany',
		'Optician',
		'Pharmacy',
		'Plumber',
		'ProfessionalService',
		'RealEstateAgent',
		'RoofingContractor',
		'SportsActivityLocation',
		'Store',
		'TouristAttraction',
		'TravelAgency',
		'Winery',
	);


	/** @var array<string, array>|null */
	private static ?array $cache = null;

	/** @var array<string, array|null> Single types built for a public page. */
	private static array $built = array();

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			/**
			 * Add or change structured data types.
			 *
			 * @param array $types Type definitions.
			 */
			self::$cache = (array) apply_filters( 'uxstudio_seo_schema_types', self::build() );
		}
		return self::$cache;
	}

	/** Forget the built list (tests, language switch). */
	public static function reset(): void {
		self::$cache = null;
		self::$built = array();
	}

	/**
	 * @param string $type Type id.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $type ): ?array {
		if ( null !== self::$cache || has_filter( 'uxstudio_seo_schema_types' ) ) {
			return self::all()[ $type ] ?? null;
		}
		// A public page needs one or two types; the whole list with its labels would cost it milliseconds.
		if ( ! array_key_exists( $type, self::$built ) ) {
			$build                = self::builders()[ $type ] ?? null;
			self::$built[ $type ] = $build ? $build() : null;
		}
		return self::$built[ $type ];
	}

	/** Default type of a post type when nothing is chosen ('' = none). */
	public static function default_for( string $post_type ): string {
		return array(
			'post'    => 'BlogPosting',
			'product' => 'Product',
		)[ $post_type ] ?? '';
	}

	/**
	 * @param string $key   Data key.
	 * @param string $label Label.
	 * @param string $type  Field type.
	 * @param string $level r (required), c (recommended) or o.
	 * @param array  $extra to, default, options, item, fields.
	 */
	private static function f( string $key, string $label, string $type = 'text', string $level = 'o', array $extra = array() ): array {
		return array(
			'key'   => $key,
			'label' => $label,
			'type'  => $type,
			'level' => array( 'r' => 'required', 'c' => 'recommended' )[ $level ] ?? 'optional',
		) + $extra;
	}

	private static function name_field( string $default = '%seo_title%', string $level = 'r', string $to = 'name' ): array {
		return self::f( 'name', __( 'Name', 'ux-studio' ), 'text', $level, array( 'to' => $to, 'default' => $default ) );
	}

	private static function description_field( string $level = 'c' ): array {
		return self::f( 'description', __( 'Description', 'ux-studio' ), 'textarea', $level, array( 'default' => '%seo_description%' ) );
	}

	private static function image_field( string $level = 'c', string $key = 'image' ): array {
		return self::f( $key, __( 'Image', 'ux-studio' ), 'image', $level, array( 'default' => '%post_thumbnail%' ) );
	}

	private static function url_field(): array {
		return self::f( 'url', __( 'Address of the page', 'ux-studio' ), 'url', 'o', array( 'default' => '%url%' ) );
	}

	private static function rating_fields(): array {
		return array(
			self::f( 'ratingValue', __( 'Average rating', 'ux-studio' ), 'number', 'c', array( 'to' => 'aggregateRating.ratingValue' ) ),
			self::f( 'ratingCount', __( 'Number of ratings', 'ux-studio' ), 'number', 'c', array( 'to' => 'aggregateRating.ratingCount' ) ),
			self::f( 'bestRating', __( 'Best rating', 'ux-studio' ), 'number', 'o', array( 'to' => 'aggregateRating.bestRating' ) ),
		);
	}

	private static function offer_fields( string $level = 'o' ): array {
		return array(
			self::f( 'price', __( 'Price', 'ux-studio' ), 'number', $level, array( 'to' => 'offers.price' ) ),
			self::f( 'priceCurrency', __( 'Currency (ISO 4217)', 'ux-studio' ), 'text', $level, array( 'to' => 'offers.priceCurrency' ) ),
			self::f(
				'availability',
				__( 'Availability', 'ux-studio' ),
				'select',
				'o',
				array(
					'to'      => 'offers.availability',
					'options' => array(
						''                              => '',
						'https://schema.org/InStock'    => __( 'In stock', 'ux-studio' ),
						'https://schema.org/OutOfStock' => __( 'Out of stock', 'ux-studio' ),
						'https://schema.org/PreOrder'   => __( 'Pre-order', 'ux-studio' ),
						'https://schema.org/SoldOut'    => __( 'Sold out', 'ux-studio' ),
					),
				)
			),
			self::f( 'offerUrl', __( 'Address of the offer', 'ux-studio' ), 'url', 'o', array( 'to' => 'offers.url', 'default' => '%url%' ) ),
		);
	}

	private static function address_fields( string $prefix = 'address', string $level = 'c' ): array {
		return array(
			self::f( 'streetAddress', __( 'Street', 'ux-studio' ), 'text', $level, array( 'to' => $prefix . '.streetAddress' ) ),
			self::f( 'addressLocality', __( 'City', 'ux-studio' ), 'text', $level, array( 'to' => $prefix . '.addressLocality' ) ),
			self::f( 'addressRegion', __( 'Region', 'ux-studio' ), 'text', 'o', array( 'to' => $prefix . '.addressRegion' ) ),
			self::f( 'postalCode', __( 'Postal code', 'ux-studio' ), 'text', 'o', array( 'to' => $prefix . '.postalCode' ) ),
			self::f( 'addressCountry', __( 'Country', 'ux-studio' ), 'text', $level, array( 'to' => $prefix . '.addressCountry' ) ),
		);
	}

	/** Objects used by the nested paths, `path => [ type, needs ]`. */
	private static function objects(): array {
		return array(
			'offers'                      => array( 'Offer', array( 'price' ) ),
			'aggregateRating'             => array( 'AggregateRating', array( 'ratingValue' ) ),
			'address'                     => array( 'PostalAddress', array() ),
			'location'                    => array( 'Place', array( 'name', 'address' ) ),
			'location.address'            => array( 'PostalAddress', array() ),
			'jobLocation'                 => array( 'Place', array( 'address' ) ),
			'jobLocation.address'         => array( 'PostalAddress', array() ),
			'geo'                         => array( 'GeoCoordinates', array( 'latitude' ) ),
			'author'                      => array( 'Person', array( 'name' ) ),
			'creator'                     => array( 'Organization', array( 'name' ) ),
			'publisher'                   => array( 'Organization', array( 'name' ) ),
			'provider'                    => array( 'Organization', array( 'name' ) ),
			'organizer'                   => array( 'Organization', array( 'name' ) ),
			'hiringOrganization'          => array( 'Organization', array( 'name' ) ),
			'worksFor'                    => array( 'Organization', array( 'name' ) ),
			'director'                    => array( 'Person', array( 'name' ) ),
			'performer'                   => array( 'PerformingGroup', array( 'name' ) ),
			'byArtist'                    => array( 'MusicGroup', array( 'name' ) ),
			'brand'                       => array( 'Brand', array( 'name' ) ),
			'partOfSeries'                => array( 'PodcastSeries', array( 'name' ) ),
			'associatedMedia'             => array( 'MediaObject', array( 'contentUrl' ) ),
			'baseSalary'                  => array( 'MonetaryAmount', array( 'value' ) ),
			'baseSalary.value'            => array( 'QuantitativeValue', array( 'value', 'minValue' ) ),
			'applicantLocationRequirements' => array( 'Country', array( 'name' ) ),
			'hasCourseInstance'           => array( 'CourseInstance', array( 'courseMode', 'courseWorkload' ) ),
			'itemReviewed'                => array( 'Thing', array( 'name' ) ),
			'reviewRating'                => array( 'Rating', array( 'ratingValue', 'alternateName' ) ),
			'review'                      => array( 'Review', array( 'positiveNotes', 'negativeNotes', 'reviewRating' ) ),
			'review.author'               => array( 'Person', array( 'name' ) ),
			'review.reviewRating'         => array( 'Rating', array( 'ratingValue' ) ),
			'claimAuthor'                 => array( 'Organization', array( 'name' ) ),
		);
	}

	private static function type( string $label, array $fields, array $extra = array() ): array {
		return $extra + array(
			'label'   => $label,
			'fields'  => $fields,
			'objects' => self::objects(),
			'any_of'  => array(),
			'page'    => false,
		);
	}

	private static function build(): array {
		return array_map( static fn ( callable $build ): array => $build(), self::builders() );
	}

	/** @return array<string, callable(): array> Functions that build the types. */
	private static function builders(): array {
		$article = static fn (): array => array(
			self::f( 'headline', __( 'Headline', 'ux-studio' ), 'text', 'r', array( 'default' => '%title%' ) ),
			self::description_field(),
			self::image_field(),
			self::f( 'datePublished', __( 'Publication date', 'ux-studio' ), 'datetime', 'c', array( 'default' => '%date(c)%' ) ),
			self::f( 'dateModified', __( 'Modification date', 'ux-studio' ), 'datetime', 'c', array( 'default' => '%modified(c)%' ) ),
			self::f( 'author', __( 'Author name', 'ux-studio' ), 'text', 'c', array( 'to' => 'author.name', 'default' => '%name%' ) ),
			self::f( 'articleSection', __( 'Section', 'ux-studio' ), 'text', 'o', array( 'default' => '%category%' ) ),
		);

		$types = array(
			'Article'       => static fn (): array => self::type( __( 'Article', 'ux-studio' ), $article() ),
			'BlogPosting'   => static fn (): array => self::type( __( 'Blog post', 'ux-studio' ), $article() ),
			'NewsArticle'   => static fn (): array => self::type( __( 'News article', 'ux-studio' ), $article() ),

			'Product'       => static fn (): array => self::type(
				__( 'Product', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::description_field(),
						self::image_field( 'r' ),
						self::f( 'brand', __( 'Brand', 'ux-studio' ), 'text', 'c', array( 'to' => 'brand.name' ) ),
						self::f( 'sku', __( 'Product code (SKU)', 'ux-studio' ), 'text', 'c' ),
						self::f( 'gtin', __( 'GTIN (EAN)', 'ux-studio' ), 'text', 'c' ),
						self::f( 'mpn', __( 'Manufacturer number (MPN)', 'ux-studio' ), 'text' ),
					),
					self::offer_fields( 'c' ),
					array( self::f( 'priceValidUntil', __( 'Price valid until', 'ux-studio' ), 'date', 'o', array( 'to' => 'offers.priceValidUntil' ) ) ),
					self::rating_fields(),
					array(
						self::f( 'reviewRating', __( 'Editorial rating', 'ux-studio' ), 'number', 'o', array( 'to' => 'review.reviewRating.ratingValue' ) ),
						self::f( 'pros', __( 'Pros (one per line)', 'ux-studio' ), 'notes', 'o', array( 'to' => 'review.positiveNotes' ) ),
						self::f( 'cons', __( 'Cons (one per line)', 'ux-studio' ), 'notes', 'o', array( 'to' => 'review.negativeNotes' ) ),
						self::f( 'reviewAuthor', __( 'Reviewer', 'ux-studio' ), 'text', 'o', array( 'to' => 'review.author.name', 'default' => '%name%' ) ),
					)
				),
				array( 'any_of' => array( array( 'price', 'ratingValue', 'reviewRating', 'pros', 'cons' ) ) )
			),

			'Recipe'        => static fn (): array => self::type(
				__( 'Recipe', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::description_field(),
						self::image_field( 'r' ),
						self::f( 'author', __( 'Author name', 'ux-studio' ), 'text', 'c', array( 'to' => 'author.name', 'default' => '%name%' ) ),
						self::f( 'datePublished', __( 'Publication date', 'ux-studio' ), 'datetime', 'c', array( 'default' => '%date(c)%' ) ),
						self::f( 'prepTime', __( 'Preparation time (ISO 8601, e.g. PT20M)', 'ux-studio' ), 'duration', 'c' ),
						self::f( 'cookTime', __( 'Cooking time (ISO 8601)', 'ux-studio' ), 'duration', 'c' ),
						self::f( 'totalTime', __( 'Total time (ISO 8601)', 'ux-studio' ), 'duration', 'c' ),
						self::f( 'recipeYield', __( 'Servings', 'ux-studio' ), 'text', 'c' ),
						self::f( 'recipeCategory', __( 'Meal type', 'ux-studio' ), 'text', 'c' ),
						self::f( 'recipeCuisine', __( 'Cuisine', 'ux-studio' ), 'text', 'c' ),
						self::f( 'keywords', __( 'Keywords', 'ux-studio' ), 'text', 'c', array( 'default' => '%keywords%' ) ),
						self::f( 'calories', __( 'Calories', 'ux-studio' ), 'text', 'c', array( 'to' => 'nutrition.calories' ) ),
						self::f( 'ingredients', __( 'Ingredients (one per line)', 'ux-studio' ), 'list', 'c', array( 'to' => 'recipeIngredient' ) ),
						self::f(
							'instructions',
							__( 'Instructions', 'ux-studio' ),
							'items',
							'c',
							array(
								'to'     => 'recipeInstructions',
								'item'   => 'HowToStep',
								'fields' => array(
									self::f( 'name', __( 'Step name', 'ux-studio' ) ),
									self::f( 'text', __( 'Text', 'ux-studio' ), 'textarea', 'r' ),
									self::f( 'image', __( 'Image', 'ux-studio' ), 'image' ),
								),
							)
						),
					),
					self::rating_fields()
				),
				array( 'objects' => self::objects() + array( 'nutrition' => array( 'NutritionInformation', array( 'calories' ) ) ) )
			),

			'Event'         => static fn (): array => self::type(
				__( 'Event', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::description_field(),
						self::image_field(),
						self::f( 'startDate', __( 'Start date', 'ux-studio' ), 'datetime', 'r' ),
						self::f( 'endDate', __( 'End', 'ux-studio' ), 'datetime', 'c' ),
						self::f(
							'eventStatus',
							__( 'Status', 'ux-studio' ),
							'select',
							'c',
							array(
								'options' => array(
									''                                     => '',
									'https://schema.org/EventScheduled'   => __( 'Scheduled', 'ux-studio' ),
									'https://schema.org/EventRescheduled' => __( 'Rescheduled', 'ux-studio' ),
									'https://schema.org/EventPostponed'   => __( 'Postponed', 'ux-studio' ),
									'https://schema.org/EventCancelled'   => __( 'Cancelled', 'ux-studio' ),
								),
							)
						),
						self::f(
							'eventAttendanceMode',
							__( 'Attendance', 'ux-studio' ),
							'select',
							'c',
							array(
								'options' => array(
									''                                                => '',
									'https://schema.org/OfflineEventAttendanceMode' => __( 'In person', 'ux-studio' ),
									'https://schema.org/OnlineEventAttendanceMode'  => __( 'Online', 'ux-studio' ),
									'https://schema.org/MixedEventAttendanceMode'   => __( 'Mixed', 'ux-studio' ),
								),
							)
						),
						self::f( 'locationName', __( 'Venue name', 'ux-studio' ), 'text', 'r', array( 'to' => 'location.name' ) ),
					),
					self::address_fields( 'location.address' ),
					array(
						self::f( 'organizer', __( 'Organizer', 'ux-studio' ), 'text', 'c', array( 'to' => 'organizer.name' ) ),
						self::f( 'performer', __( 'Performer', 'ux-studio' ), 'text', 'c', array( 'to' => 'performer.name' ) ),
					),
					self::offer_fields( 'c' )
				)
			),

			'Course'        => static fn (): array => self::type(
				__( 'Course', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::description_field( 'r' ),
						self::f( 'provider', __( 'Provider', 'ux-studio' ), 'text', 'c', array( 'to' => 'provider.name', 'default' => '%org_name%' ) ),
						self::f( 'courseMode', __( 'Course mode (online, onsite, blended)', 'ux-studio' ), 'text', 'c', array( 'to' => 'hasCourseInstance.courseMode' ) ),
						self::f( 'courseWorkload', __( 'Workload (ISO 8601)', 'ux-studio' ), 'duration', 'c', array( 'to' => 'hasCourseInstance.courseWorkload' ) ),
					),
					self::offer_fields( 'c' )
				)
			),

			'Book'          => static fn (): array => self::type(
				__( 'Book', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::url_field(),
						self::image_field(),
						self::f( 'author', __( 'Author name', 'ux-studio' ), 'text', 'r', array( 'to' => 'author.name' ) ),
						self::f( 'isbn', __( 'ISBN', 'ux-studio' ), 'text', 'c' ),
						self::f( 'bookEdition', __( 'Edition', 'ux-studio' ) ),
						self::f(
							'bookFormat',
							__( 'Format', 'ux-studio' ),
							'select',
							'o',
							array(
								'options' => array(
									''                                  => '',
									'https://schema.org/EBook'         => __( 'E-book', 'ux-studio' ),
									'https://schema.org/Hardcover'     => __( 'Hardcover', 'ux-studio' ),
									'https://schema.org/Paperback'     => __( 'Paperback', 'ux-studio' ),
									'https://schema.org/AudiobookFormat' => __( 'Audiobook', 'ux-studio' ),
								),
							)
						),
					),
					self::rating_fields()
				)
			),

			'JobPosting'    => static fn (): array => self::type(
				__( 'Job posting', 'ux-studio' ),
				array_merge(
					array(
						self::f( 'title', __( 'Job title', 'ux-studio' ), 'text', 'r', array( 'default' => '%title%' ) ),
						self::description_field( 'r' ),
						self::f( 'datePosted', __( 'Date posted', 'ux-studio' ), 'date', 'r', array( 'default' => '%date(Y-m-d)%' ) ),
						self::f( 'validThrough', __( 'Valid through', 'ux-studio' ), 'datetime', 'c' ),
						self::f( 'hiringOrganization', __( 'Hiring organization', 'ux-studio' ), 'text', 'r', array( 'to' => 'hiringOrganization.name', 'default' => '%org_name%' ) ),
						self::f( 'employmentType', __( 'Employment type (FULL_TIME, PART_TIME, ...)', 'ux-studio' ), 'text', 'c' ),
						self::f( 'jobLocationType', __( 'Remote job (TELECOMMUTE)', 'ux-studio' ), 'text' ),
						self::f( 'applicantCountry', __( 'Applicants must be in', 'ux-studio' ), 'text', 'o', array( 'to' => 'applicantLocationRequirements.name' ) ),
						self::f( 'salaryCurrency', __( 'Currency (ISO 4217)', 'ux-studio' ), 'text', 'c', array( 'to' => 'baseSalary.currency' ) ),
						self::f( 'salary', __( 'Salary', 'ux-studio' ), 'number', 'c', array( 'to' => 'baseSalary.value.value' ) ),
						self::f( 'salaryMin', __( 'Salary from', 'ux-studio' ), 'number', 'o', array( 'to' => 'baseSalary.value.minValue' ) ),
						self::f( 'salaryMax', __( 'Salary to', 'ux-studio' ), 'number', 'o', array( 'to' => 'baseSalary.value.maxValue' ) ),
						self::f( 'salaryUnit', __( 'Salary period (HOUR, DAY, WEEK, MONTH, YEAR)', 'ux-studio' ), 'text', 'c', array( 'to' => 'baseSalary.value.unitText' ) ),
					),
					self::address_fields( 'jobLocation.address' )
				)
			),

			'MusicGroup'    => static fn (): array => self::type(
				__( 'Music group', 'ux-studio' ),
				array(
					self::name_field( '%title%' ),
					self::description_field(),
					self::image_field(),
					self::url_field(),
					self::f( 'genre', __( 'Genre', 'ux-studio' ) ),
					self::f( 'sameAs', __( 'Profiles (one address per line)', 'ux-studio' ), 'list' ),
				)
			),
			'MusicAlbum'    => static fn (): array => self::type(
				__( 'Music album', 'ux-studio' ),
				array(
					self::name_field( '%title%' ),
					self::image_field(),
					self::f( 'artist', __( 'Artist', 'ux-studio' ), 'text', 'c', array( 'to' => 'byArtist.name' ) ),
					self::f( 'genre', __( 'Genre', 'ux-studio' ) ),
					self::f( 'datePublished', __( 'Publication date', 'ux-studio' ), 'date' ),
					self::f(
						'tracks',
						__( 'Tracks', 'ux-studio' ),
						'items',
						'o',
						array(
							'to'     => 'track',
							'item'   => 'MusicRecording',
							'fields' => array(
								self::f( 'name', __( 'Name', 'ux-studio' ), 'text', 'r' ),
								self::f( 'duration', __( 'Duration (ISO 8601)', 'ux-studio' ), 'duration' ),
							),
						)
					),
				)
			),

			'VideoObject'   => static fn (): array => self::type(
				__( 'Video', 'ux-studio' ),
				array(
					self::name_field( '%title%' ),
					self::description_field(),
					self::f( 'thumbnailUrl', __( 'Thumbnail', 'ux-studio' ), 'image', 'r', array( 'default' => '%post_thumbnail%' ) ),
					self::f( 'uploadDate', __( 'Upload date', 'ux-studio' ), 'datetime', 'r', array( 'default' => '%date(c)%' ) ),
					self::f( 'duration', __( 'Duration (ISO 8601)', 'ux-studio' ), 'duration', 'c' ),
					self::f( 'contentUrl', __( 'Address of the video file', 'ux-studio' ), 'url', 'c' ),
					self::f( 'embedUrl', __( 'Address of the player', 'ux-studio' ), 'url', 'c' ),
				)
			),

			'Person'        => static fn (): array => self::type(
				__( 'Person', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::description_field(),
						self::image_field(),
						self::url_field(),
						self::f( 'jobTitle', __( 'Job title', 'ux-studio' ) ),
						self::f( 'worksFor', __( 'Works for', 'ux-studio' ), 'text', 'o', array( 'to' => 'worksFor.name' ) ),
						self::f( 'email', __( 'Email', 'ux-studio' ) ),
						self::f( 'telephone', __( 'Phone', 'ux-studio' ) ),
						self::f( 'sameAs', __( 'Profiles (one address per line)', 'ux-studio' ), 'list' ),
					),
					self::address_fields( 'address', 'o' )
				)
			),

			'Service'       => static fn (): array => self::type(
				__( 'Service', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::description_field(),
						self::image_field( 'o' ),
						self::f( 'serviceType', __( 'Service type', 'ux-studio' ), 'text', 'c' ),
						self::f( 'provider', __( 'Provider', 'ux-studio' ), 'text', 'c', array( 'to' => 'provider.name', 'default' => '%org_name%' ) ),
						self::f( 'areaServed', __( 'Area served', 'ux-studio' ) ),
					),
					self::offer_fields(),
					self::rating_fields()
				)
			),

			'SoftwareApplication' => static fn (): array => self::type(
				__( 'Software application', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::description_field(),
						self::image_field( 'o' ),
						self::f( 'operatingSystem', __( 'Operating system', 'ux-studio' ), 'text', 'c' ),
						self::f( 'applicationCategory', __( 'Category', 'ux-studio' ), 'text', 'c' ),
					),
					self::offer_fields( 'r' ),
					self::rating_fields()
				)
			),

			'Review'        => static fn (): array => self::type(
				__( 'Review', 'ux-studio' ),
				array(
					self::f( 'itemName', __( 'Reviewed item', 'ux-studio' ), 'text', 'r', array( 'to' => 'itemReviewed.name', 'default' => '%title%' ) ),
					self::f( 'itemType', __( 'Type of the reviewed item (Product, Book, ...)', 'ux-studio' ), 'text', 'c', array( 'to' => 'itemReviewed.@type' ) ),
					self::f( 'ratingValue', __( 'Rating', 'ux-studio' ), 'number', 'r', array( 'to' => 'reviewRating.ratingValue' ) ),
					self::f( 'bestRating', __( 'Best rating', 'ux-studio' ), 'number', 'o', array( 'to' => 'reviewRating.bestRating', 'default' => '5' ) ),
					self::f( 'worstRating', __( 'Worst rating', 'ux-studio' ), 'number', 'o', array( 'to' => 'reviewRating.worstRating' ) ),
					self::f( 'author', __( 'Reviewer', 'ux-studio' ), 'text', 'r', array( 'to' => 'author.name', 'default' => '%name%' ) ),
					self::f( 'reviewBody', __( 'Text of the review', 'ux-studio' ), 'textarea', 'c', array( 'default' => '%excerpt%' ) ),
					self::f( 'pros', __( 'Pros (one per line)', 'ux-studio' ), 'notes', 'o', array( 'to' => 'positiveNotes' ) ),
					self::f( 'cons', __( 'Cons (one per line)', 'ux-studio' ), 'notes', 'o', array( 'to' => 'negativeNotes' ) ),
				)
			),

			'FAQPage'       => static fn (): array => self::type(
				__( 'Questions and answers', 'ux-studio' ),
				array(
					self::f(
						'questions',
						__( 'Questions', 'ux-studio' ),
						'items',
						'r',
						array(
							'to'     => 'mainEntity',
							'item'   => 'Question',
							'fields' => array(
								self::f( 'name', __( 'Question', 'ux-studio' ), 'text', 'r' ),
								self::f( 'answer', __( 'Answer', 'ux-studio' ), 'textarea', 'r', array( 'to' => 'acceptedAnswer.text' ) ),
							),
						)
					),
				),
				array( 'objects' => array( 'acceptedAnswer' => array( 'Answer', array( 'text' ) ) ) )
			),

			'HowTo'         => static fn (): array => self::type(
				__( 'How-to guide', 'ux-studio' ),
				array(
					self::name_field( '%title%' ),
					self::description_field( 'o' ),
					self::image_field( 'o' ),
					self::f( 'totalTime', __( 'Total time (ISO 8601)', 'ux-studio' ), 'duration' ),
					self::f(
						'steps',
						__( 'Steps', 'ux-studio' ),
						'items',
						'r',
						array(
							'to'     => 'step',
							'item'   => 'HowToStep',
							'fields' => array(
								self::f( 'name', __( 'Step name', 'ux-studio' ) ),
								self::f( 'text', __( 'Text', 'ux-studio' ), 'textarea', 'r' ),
								self::f( 'image', __( 'Image', 'ux-studio' ), 'image' ),
								self::f( 'url', __( 'Address of the step', 'ux-studio' ), 'url' ),
							),
						)
					),
				)
			),

			'Dataset'       => static fn (): array => self::type(
				__( 'Dataset', 'ux-studio' ),
				array(
					self::name_field( '%title%' ),
					self::description_field( 'r' ),
					self::url_field(),
					self::f( 'license', __( 'License address', 'ux-studio' ), 'url', 'c' ),
					self::f( 'creator', __( 'Creator', 'ux-studio' ), 'text', 'c', array( 'to' => 'creator.name', 'default' => '%org_name%' ) ),
					self::f( 'keywords', __( 'Keywords', 'ux-studio' ), 'text', 'c', array( 'default' => '%keywords%' ) ),
					self::f(
						'distribution',
						__( 'Downloads', 'ux-studio' ),
						'items',
						'o',
						array(
							'item'   => 'DataDownload',
							'fields' => array(
								self::f( 'encodingFormat', __( 'File format', 'ux-studio' ) ),
								self::f( 'contentUrl', __( 'Address of the file', 'ux-studio' ), 'url', 'r' ),
							),
						)
					),
				)
			),

			'ClaimReview'   => static fn (): array => self::type(
				__( 'Fact check', 'ux-studio' ),
				array(
					self::f( 'claimReviewed', __( 'Claim being checked', 'ux-studio' ), 'text', 'r' ),
					self::url_field(),
					self::f( 'datePublished', __( 'Publication date', 'ux-studio' ), 'date', 'c', array( 'default' => '%date(Y-m-d)%' ) ),
					self::f( 'author', __( 'Author of the check', 'ux-studio' ), 'text', 'r', array( 'to' => 'author.name', 'default' => '%org_name%' ) ),
					self::f( 'ratingValue', __( 'Rating', 'ux-studio' ), 'number', 'c', array( 'to' => 'reviewRating.ratingValue' ) ),
					self::f( 'bestRating', __( 'Best rating', 'ux-studio' ), 'number', 'o', array( 'to' => 'reviewRating.bestRating' ) ),
					self::f( 'verdict', __( 'Verdict (e.g. False)', 'ux-studio' ), 'text', 'r', array( 'to' => 'reviewRating.alternateName' ) ),
					self::f( 'claimAuthor', __( 'Who made the claim', 'ux-studio' ), 'text', 'c', array( 'to' => 'itemReviewed.author.name' ) ),
					self::f( 'claimDate', __( 'When the claim was made', 'ux-studio' ), 'date', 'o', array( 'to' => 'itemReviewed.datePublished' ) ),
				),
				array(
					'objects' => array_merge(
						self::objects(),
						array(
							'author'              => array( 'Organization', array( 'name' ) ),
							'itemReviewed'        => array( 'Claim', array() ),
							'itemReviewed.author' => array( 'Organization', array( 'name' ) ),
						)
					),
				)
			),

			'Movie'         => static fn (): array => self::type(
				__( 'Movie', 'ux-studio' ),
				array_merge(
					array(
						self::name_field( '%title%' ),
						self::image_field( 'r' ),
						self::f( 'director', __( 'Director', 'ux-studio' ), 'text', 'c', array( 'to' => 'director.name' ) ),
						self::f( 'dateCreated', __( 'Release date', 'ux-studio' ), 'date', 'c' ),
					),
					self::rating_fields()
				)
			),

			'PodcastEpisode' => static fn (): array => self::type(
				__( 'Podcast episode', 'ux-studio' ),
				array(
					self::name_field( '%title%' ),
					self::description_field(),
					self::url_field(),
					self::f( 'datePublished', __( 'Publication date', 'ux-studio' ), 'date', 'c', array( 'default' => '%date(Y-m-d)%' ) ),
					self::f( 'duration', __( 'Duration (ISO 8601)', 'ux-studio' ), 'duration', 'o', array( 'to' => 'timeRequired' ) ),
					self::f( 'audioUrl', __( 'Address of the audio file', 'ux-studio' ), 'url', 'c', array( 'to' => 'associatedMedia.contentUrl' ) ),
					self::f( 'series', __( 'Name of the podcast', 'ux-studio' ), 'text', 'c', array( 'to' => 'partOfSeries.name' ) ),
				)
			),
		);

		$local_fields = static fn (): array => array_merge(
			array(
				self::name_field( '%org_name%' ),
				self::description_field( 'o' ),
				self::image_field(),
				self::url_field(),
				self::f( 'telephone', __( 'Phone', 'ux-studio' ), 'text', 'c' ),
				self::f( 'email', __( 'Email', 'ux-studio' ) ),
				self::f( 'priceRange', __( 'Price range', 'ux-studio' ), 'text', 'c' ),
			),
			self::address_fields( 'address', 'r' ),
			array(
				self::f( 'latitude', __( 'Latitude', 'ux-studio' ), 'number', 'c', array( 'to' => 'geo.latitude' ) ),
				self::f( 'longitude', __( 'Longitude', 'ux-studio' ), 'number', 'c', array( 'to' => 'geo.longitude' ) ),
				self::f( 'openingHours', __( 'Opening hours, e.g. Mo-Fr 09:00-17:00 (one per line)', 'ux-studio' ), 'list', 'c' ),
			),
			self::rating_fields()
		);
		foreach ( array_merge( self::LOCAL_TYPES, array( 'Restaurant' ) ) as $name ) {
			$food           = in_array( $name, array( 'FoodEstablishment', 'Bakery', 'BarOrPub', 'CafeOrCoffeeShop', 'Restaurant' ), true );
			$label          = 'Restaurant' === $name ? static fn (): string => __( 'Restaurant', 'ux-studio' ) : static fn (): string => self::local_label( $name );
			$types[ $name ] = static fn (): array => self::type( $label(), array_merge( $local_fields(), $food ? self::food_fields() : array() ), array( 'group' => 'local' ) );
		}

		foreach ( array(
			'AboutPage'      => static fn (): string => __( 'About page', 'ux-studio' ),
			'ContactPage'    => static fn (): string => __( 'Contact page', 'ux-studio' ),
			'CollectionPage' => static fn (): string => __( 'Collection page', 'ux-studio' ),
			'ProfilePage'    => static fn (): string => __( 'Profile page', 'ux-studio' ),
		) as $name => $label ) {
			$types[ $name ] = static fn (): array => self::type( $label(), array(), array( 'page' => true ) );
		}

		return $types;
	}

	private static function food_fields(): array {
		return array(
			self::f( 'servesCuisine', __( 'Cuisine', 'ux-studio' ), 'text', 'c' ),
			self::f( 'menu', __( 'Address of the menu', 'ux-studio' ), 'url', 'c' ),
			self::f( 'acceptsReservations', __( 'Accepts reservations (yes, no or address)', 'ux-studio' ), 'text' ),
		);
	}

	/** Readable names of business types. */
	public static function local_label( string $name ): string {
		$labels = array(
			'LocalBusiness'          => __( 'Local business', 'ux-studio' ),
			'AnimalShelter'          => __( 'Animal shelter', 'ux-studio' ),
			'AutoRepair'             => __( 'Car repair', 'ux-studio' ),
			'AutoDealer'             => __( 'Car dealer', 'ux-studio' ),
			'Bakery'                 => __( 'Bakery', 'ux-studio' ),
			'BarOrPub'               => __( 'Bar or pub', 'ux-studio' ),
			'BeautySalon'            => __( 'Beauty salon', 'ux-studio' ),
			'CafeOrCoffeeShop'       => __( 'Cafe', 'ux-studio' ),
			'ChildCare'              => __( 'Child care', 'ux-studio' ),
			'Dentist'                => __( 'Dentist', 'ux-studio' ),
			'Electrician'            => __( 'Electrician', 'ux-studio' ),
			'FinancialService'       => __( 'Financial service', 'ux-studio' ),
			'FoodEstablishment'      => __( 'Food establishment', 'ux-studio' ),
			'GolfCourse'             => __( 'Golf course', 'ux-studio' ),
			'HairSalon'              => __( 'Hair salon', 'ux-studio' ),
			'HealthClub'             => __( 'Health club', 'ux-studio' ),
			'Hotel'                  => __( 'Hotel', 'ux-studio' ),
			'InsuranceAgency'        => __( 'Insurance agency', 'ux-studio' ),
			'LegalService'           => __( 'Legal service', 'ux-studio' ),
			'Library'                => __( 'Library', 'ux-studio' ),
			'LodgingBusiness'        => __( 'Accommodation', 'ux-studio' ),
			'MedicalBusiness'        => __( 'Medical practice', 'ux-studio' ),
			'MovingCompany'          => __( 'Moving company', 'ux-studio' ),
			'Optician'               => __( 'Optician', 'ux-studio' ),
			'Pharmacy'               => __( 'Pharmacy', 'ux-studio' ),
			'Plumber'                => __( 'Plumber', 'ux-studio' ),
			'ProfessionalService'    => __( 'Professional service', 'ux-studio' ),
			'RealEstateAgent'        => __( 'Real estate agent', 'ux-studio' ),
			'RoofingContractor'      => __( 'Roofing contractor', 'ux-studio' ),
			'SportsActivityLocation' => __( 'Sports facility', 'ux-studio' ),
			'Store'                  => __( 'Store', 'ux-studio' ),
			'TouristAttraction'      => __( 'Tourist attraction', 'ux-studio' ),
			'TravelAgency'           => __( 'Travel agency', 'ux-studio' ),
			'Winery'                 => __( 'Winery', 'ux-studio' ),
		);
		return $labels[ $name ] ?? $name;
	}
}
