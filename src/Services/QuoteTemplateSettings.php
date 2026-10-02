<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Company-wide defaults for the quote "letter" template: the Historik/Tilbud
 * introduction paragraphs and the phase/includes checklist that a new quote
 * starts from. Each quote's own snapshot can then diverge from these
 * defaults, the same way CompanySettings defaults get copied onto a quote
 * at creation time and can be edited afterwards.
 *
 * Defaults follow the company's chosen economic locale (da_DK/en_US), the
 * same way CompanySettings::mailDefaults() switches its literal template
 * text by locale rather than by the WordPress admin language.
 */
final class QuoteTemplateSettings {

	private const OPTION = 'nimble_ltc_quote_template_settings';

	public function __construct( private readonly CompanySettings $settings ) {
	}

	/** @return array<string,mixed> */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( $this->defaults(), is_array( $stored ) ? $stored : array() );
	}

	/** @param array<string,mixed> $raw @return array<string,mixed> */
	public function save( array $raw ): array {
		$current = $this->get();
		$next    = array(
			'history_intro'    => sanitize_textarea_field( (string) ( $raw['history_intro'] ?? $current['history_intro'] ) ),
			'offer_intro'      => sanitize_textarea_field( (string) ( $raw['offer_intro'] ?? $current['offer_intro'] ) ),
			'default_phases'   => $this->sanitizePhases( is_array( $raw['default_phases'] ?? null ) ? $raw['default_phases'] : $current['default_phases'] ),
			'default_includes' => $this->sanitizeIncludes( is_array( $raw['default_includes'] ?? null ) ? $raw['default_includes'] : $current['default_includes'] ),
		);
		update_option( self::OPTION, $next, false );
		return $next;
	}

	/**
	 * Fresh, editable copies of the defaults for a newly created quote.
	 *
	 * @return array{history_text:string,offer_intro:string,phases:list<array<string,mixed>>,includes:list<array<string,mixed>>}
	 */
	public function snapshotDefaults(): array {
		$settings = $this->get();
		return array(
			'history_text' => (string) $settings['history_intro'],
			'offer_intro'  => (string) $settings['offer_intro'],
			'phases'       => $settings['default_phases'],
			'includes'     => $settings['default_includes'],
		);
	}

	/** @param mixed $phases @return list<array{title:string,description:string}> */
	private function sanitizePhases( mixed $phases ): array {
		$clean = array();
		foreach ( is_array( $phases ) ? $phases : array() as $phase ) {
			if ( ! is_array( $phase ) ) {
				continue;
			}
			$title = sanitize_text_field( (string) ( $phase['title'] ?? '' ) );
			if ( $title === '' ) {
				continue;
			}
			$clean[] = array(
				'title'       => $title,
				'description' => sanitize_textarea_field( (string) ( $phase['description'] ?? '' ) ),
			);
			if ( count( $clean ) >= 40 ) {
				break;
			}
		}
		return $clean;
	}

	/** @param mixed $includes @return list<array{label:string,included:bool}> */
	private function sanitizeIncludes( mixed $includes ): array {
		$clean = array();
		foreach ( is_array( $includes ) ? $includes : array() as $include ) {
			if ( ! is_array( $include ) ) {
				continue;
			}
			$label = sanitize_text_field( (string) ( $include['label'] ?? '' ) );
			if ( $label === '' ) {
				continue;
			}
			$clean[] = array(
				'label'    => $label,
				'included' => ! empty( $include['included'] ),
			);
			if ( count( $clean ) >= 60 ) {
				break;
			}
		}
		return $clean;
	}

	/** @return array<string,mixed> */
	private function defaults(): array {
		$isDanish = ( $this->settings->get()['locale'] ?? 'en_US' ) === 'da_DK';
		if ( ! $isDanish ) {
			return array(
				'history_intro'    => 'The client wishes to build [describe the project].',
				'offer_intro'      => "{company_name} offers to carry out the work described below, based on the fixed phases of the project.\n\n{company_name} keeps all documentation and reporting in one shared project folder.",
				'default_phases'   => array(
					array( 'title' => 'Introduction', 'description' => 'Review of drawings, layout and contract.' ),
					array( 'title' => 'Construction start', 'description' => 'Kick-off meeting: the site is photographed and any deviations reviewed.' ),
					array( 'title' => 'Earthworks', 'description' => 'Excavation, depth and moisture/water are checked.' ),
					array( 'title' => 'Concrete slab', 'description' => 'Review of foundation, insulation, heating, drainage etc.' ),
					array( 'title' => 'Roof structure', 'description' => 'Review of fixings, load-bearing walls and internal partitions.' ),
					array( 'title' => 'Facade build-up', 'description' => 'Review of insulation, vapour barrier, wind bracing and brickwork.' ),
					array( 'title' => 'Masonry work', 'description' => 'Levelling, wet rooms, tiling, grouting and brickwork.' ),
					array( 'title' => 'Carpentry work', 'description' => 'Review of windows, floors, cabinets, panelling etc.' ),
					array( 'title' => 'Walkthrough (2 weeks)', 'description' => 'Review of finish (incl. painting) – snag list.' ),
					array( 'title' => 'Handover', 'description' => 'Handover / key transfer.' ),
					array( 'title' => 'Spot inspections', 'description' => 'Two unannounced site inspections are carried out during the build period.' ),
				),
				'default_includes' => array(
					array( 'label' => 'Discussion and agreement of the client’s wishes and needs', 'included' => false ),
					array( 'label' => 'Preparation of the decision basis', 'included' => false ),
					array( 'label' => 'Preparation of architectural drawings', 'included' => false ),
					array( 'label' => 'Preparation of structural calculations / engineering', 'included' => false ),
					array( 'label' => 'Authority processing', 'included' => false ),
					array( 'label' => 'Preparation of the main project, incl. tender material', 'included' => false ),
					array( 'label' => 'Obtaining quotes from tradespeople/contractors', 'included' => false ),
					array( 'label' => 'Evaluation of quotes and recommendation', 'included' => false ),
					array( 'label' => 'Construction management and coordination of tradespeople/contractors', 'included' => false ),
					array( 'label' => 'Supervision of the works and any quality control', 'included' => true ),
					array( 'label' => 'Holding site meetings and reporting to the client', 'included' => true ),
					array( 'label' => 'Construction accounts, invoice attestation etc.', 'included' => true ),
					array( 'label' => 'Snag review and handover', 'included' => true ),
				),
			);
		}

		return array(
			'history_intro'    => 'Bygherre ønsker opførelse af [beskriv projektet].',
			'offer_intro'      => "{company_name} tilbyder udførelse af det nedenfor beskrevne arbejde, ud fra foruddefinerede faser i projektet.\n\n{company_name} opretter en fælles sagsmappe, hvor al dokumentation og afrapportering samles.",
			'default_phases'   => array(
				array( 'title' => 'Indledning', 'description' => 'Gennemgang af tegninger/indretning og kontrakt.' ),
				array( 'title' => 'Opstart', 'description' => 'Opstartsmøde: grunden fotograferes, og eventuelle afvigelser gennemgås.' ),
				array( 'title' => 'Jordarbejde', 'description' => 'Udgravning, dybde og fugt/vand mm. tjekkes.' ),
				array( 'title' => 'Betondæk', 'description' => 'Gennemgang af fundament, isolering, varme, afløb mm.' ),
				array( 'title' => 'Tagkonstruktion', 'description' => 'Gennemgang af befæstelser, bagmure og indvendige adskillelser.' ),
				array( 'title' => 'Facadeopbygning', 'description' => 'Gennemgang af isolering, fugtspærre, vindtræk og murværk.' ),
				array( 'title' => 'Murerarbejde', 'description' => 'Nivellering, vådrum, fliser, fuger og murværk.' ),
				array( 'title' => 'Tømrerarbejde', 'description' => 'Gennemgang af vinduer, gulve, skabe, paneler mm.' ),
				array( 'title' => 'Gennemgang (2 uger)', 'description' => 'Gennemgang af finish (herunder malerarbejde mm.) – mangelliste.' ),
				array( 'title' => 'Afleveringsforretning', 'description' => 'Aflevering/nøgleoverdragelse.' ),
				array( 'title' => 'Sporadiske tilsyn', 'description' => 'Der udføres 2 stk. uanmeldte byggesyn i byggeperioden.' ),
			),
			'default_includes' => array(
				array( 'label' => 'Drøftelse og fastlæggelse af bygherres ønsker og behov', 'included' => false ),
				array( 'label' => 'Udarbejdelse af beslutningsgrundlag', 'included' => false ),
				array( 'label' => 'Udarbejdelse af arkitekttegninger', 'included' => false ),
				array( 'label' => 'Udarbejdelse af statiske beregninger / ingeniør', 'included' => false ),
				array( 'label' => 'Myndighedsbehandling', 'included' => false ),
				array( 'label' => 'Udarbejdelse af hovedprojekt, inkl. udbudsmateriale', 'included' => false ),
				array( 'label' => 'Indhentning af tilbud fra håndværkere/entreprenører', 'included' => false ),
				array( 'label' => 'Vurdering af tilbud og anbefaling heraf', 'included' => false ),
				array( 'label' => 'Byggestyring og koordinering af håndværkere/entreprenører', 'included' => false ),
				array( 'label' => 'Tilsyn med arbejdets udførelse og evt. KS (kvalitetsstandard)', 'included' => true ),
				array( 'label' => 'Afholdelse af byggemøder og afrapportering til bygherre', 'included' => true ),
				array( 'label' => 'Byggeregnskab, attestering af fakturaer etc.', 'included' => true ),
				array( 'label' => 'Mangelgennemgang og afleveringsforretning', 'included' => true ),
			),
		);
	}
}
