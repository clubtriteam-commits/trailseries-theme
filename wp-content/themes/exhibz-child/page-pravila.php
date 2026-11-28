<?php
declare( strict_types=1 );
/**
 * Template Name: Правила
 *
 * Template for the Правила page (slug: pravila). Owner-approved mockup
 * 2026-11-28 (docs/mockups/pravila.html): one points rule shown once
 * ("макс + 1 − място") instead of four tall tables, key facts on top, a
 * points calculator, bonus races as cards, participation rules (moved from
 * the old site) as an accordion.
 *
 * Static content, no database queries. The numbers mirror the scoring code
 * (page-klasiraniya.php tsr_points(), TSR_Scoring::BONUS_MAX).
 *
 * @package exhibz-child
 */

get_header();

$tsr_pr_tabs = array(
	'tochki'   => 'Точки',
	'bonus'    => 'Бонус състезания',
	'ranking'  => 'Ранкинг',
	'uchastie' => 'Правила за участие',
);

// Season 14 (2026) bonus races: distance => maximum points.
$tsr_pr_bonus = array(
	array( '7 Hills Run', '20 септември', array( '26 км' => 20, '19 км' => 15, '13 км' => 10, '6 км' => 5 ) ),
	array( 'Buhovo Half Marathon', '18 октомври', array( '21 км' => 20, '10 км' => 15 ) ),
	array( 'The Cactus Run', '8 ноември', array( '21,5 км' => 20, '15 км' => 15, '7 км' => 10 ) ),
);

// Participation rules (text of the old site's rules page, owner 2026-11-28).
$tsr_pr_rules = array(
	'Трасе и маркировка' => array(
		'Маркировка има на всеки 200 метра или по-често: флагчета, ленти, маркировка със спрей или друга.',
		'Ако участник се обърка или изгуби, трябва да се върне в изходната точка и след това да продължи надпреварата.',
	),
	'Класиране и дисквалификация' => array(
		'Участниците се класират по реда на завършване в дистанцията, за която са регистрирани. Преместване на друга дистанция може да се направи само преди старта.',
		'Времеизмерване и класиране има само за завършилите състезанието по маркираното от организаторите трасе.',
		'Ако участник скъси трасето, следва дисквалификация от главния съдия или организатора. Ако забележите, че състезател е скъсил трасето, съобщете в рамките на 10 минути след като финиширате.',
		'Дисквалификацията се извършва от главния съдия след изслушване на жалбата, подадена от друг съдия, маршал или състезател.',
		'Статусите DNF, DNS и DSQ се определят от времеизмерването. Време до статус DNF, когато има такова, е само информативно (например за една обиколка) и не е финиш.',
	),
	'Жалби' => array(
		'Ако не бъде подадена жалба, че даден състезател е скъсил маршрута, резултатите остават такива, каквито са записани от съдиите на финала. Други решения може да вземе главният съдия или организаторът на състезанието.',
	),
	'Отмяна и опазване на природата' => array(
		'Организаторите си запазват правото да отменят или прекратят състезанието във всеки момент, когато това се налага от съображения за сигурност.',
		'Всички участници са длъжни да опазват околната среда, да не унищожават или увреждат растителни и животински видове, да спазват специфичните законови изисквания при преминаване през национални паркове и други защитени местности и да не палят огън извън определените за това места.',
	),
);
?>

<div class="tsr-page-hero">
	<div class="tsr-container">
		<p class="tsr-page-hero__kicker">Trail Series</p>
		<h1 class="tsr-page-hero__title">Правила</h1>
		<p class="tsr-page-hero__subtitle">
			Как се печелят точки в годишния ранкинг и какво се очаква от всеки участник на трасето
		</p>
	</div>
</div>

<nav class="tsr-ev__tabs" aria-label="Раздели на страницата">
	<ul class="tsr-container">
		<?php foreach ( $tsr_pr_tabs as $tsr_anchor => $tsr_label ) : ?>
			<li><a href="#<?php echo esc_attr( $tsr_anchor ); ?>"><?php echo esc_html( $tsr_label ); ?></a></li>
		<?php endforeach; ?>
	</ul>
</nav>
<script>
( function () {
	// Keep the section bar under the (shrinking) sticky header.
	var nav = document.currentScript.previousElementSibling, head = document.getElementById( 'masthead' );
	var place = function () {
		var h = head ? Math.round( head.getBoundingClientRect().height ) : 0;
		nav.style.top = h + 'px';
		document.documentElement.style.setProperty( '--tsr-ev-offset', ( h + nav.offsetHeight + 12 ) + 'px' );
	};
	window.addEventListener( 'scroll', place, { passive: true } );
	window.addEventListener( 'resize', place );
	place();
}() );
</script>

<main id="main" class="tsr-page-content tsr-pr">
	<div class="tsr-container">

		<?php tsr_page_breadcrumbs( 'Правила' ); ?>

		<div class="tsr-pr-facts">
			<div class="tsr-pr-fact"><b>Два ранкинга</b><span>Отделно за мъже и за жени. Възрастта няма значение.</span></div>
			<div class="tsr-pr-fact"><b>Само финиш носи точки</b><span>DNS, DNF, DSQ и OTL не носят точки.</span></div>
			<div class="tsr-pr-fact"><b>Медали само за подиума</b><span>Медали за финиширал няма.</span></div>
			<div class="tsr-pr-fact"><b>Без деца и щафети</b><span>Детските бягания и щафетите не носят точки.</span></div>
		</div>

		<?php // ── Points ── ?>
		<section class="tsr-pr-sec" id="tochki">
			<div class="tsr-pr-sec__l">
				<h2>Точки</h2>
				<p>Едно правило за всички дистанции.</p>
			</div>
			<div class="tsr-pr-sec__c">
				<p>
					TrailSeries.bg събира резултатите от всички състезания в сезона и
					изгражда годишен ранкинг. Точките се присъждат според заетото място
					в съответната дистанция, в класирането на съответния пол.
				</p>
				<div class="tsr-pr-rule">
					<code>точки = макс + 1 &minus; място</code>
					<span>Победителят взима максимума на дистанцията. Всяко следващо място взима с 1 точка по-малко.</span>
				</div>

				<h3>Колко е максимумът?</h3>
				<ul class="tsr-pr-max">
					<li><div class="tsr-pr-max__p">5<small>точки</small></div><div><b>Къса дистанция</b><span>под 8 км · точки за първите 5</span></div></li>
					<li><div class="tsr-pr-max__p">10<small>точки</small></div><div><b>Средна дистанция</b><span>8–13,9 км · точки за първите 10</span></div></li>
					<li><div class="tsr-pr-max__p">15<small>точки</small></div><div><b>Дълга дистанция</b><span>14 км и повече · точки за първите 15</span></div></li>
					<li class="is-bonus"><div class="tsr-pr-max__p">20<small>точки</small></div><div><b>Най-дългата дистанция в бонус състезание</b><span>точки за първите 20 · останалите дистанции: 15, 10 и 5</span></div></li>
				</ul>

				<div class="tsr-pr-calc" data-tsr-pr-calc hidden>
					<h3>Провери колко точки носи едно място</h3>
					<div class="tsr-pr-calc__row">
						<label for="tsr-pr-max">Дистанция
							<select id="tsr-pr-max">
								<option value="5">Къса (под 8 км)</option>
								<option value="10" selected>Средна (8–13,9 км)</option>
								<option value="15">Дълга (14+ км)</option>
								<option value="20">Бонус: най-дългата</option>
								<option value="15">Бонус: дългата</option>
								<option value="10">Бонус: средната</option>
								<option value="5">Бонус: късата</option>
							</select>
						</label>
						<label for="tsr-pr-place">Място
							<input id="tsr-pr-place" type="number" min="1" max="999" value="3" inputmode="numeric">
						</label>
						<div class="tsr-pr-calc__out" aria-live="polite"><span>8</span> <small>точки</small></div>
					</div>
				</div>

				<details class="tsr-pr-more">
					<summary>Виж пълната таблица по места</summary>
					<div class="tsr-pr-tbl">
						<table>
							<thead><tr><th scope="col">Място</th><th scope="col">Макс 5</th><th scope="col">Макс 10</th><th scope="col">Макс 15</th><th scope="col">Макс 20</th></tr></thead>
							<tbody>
								<?php for ( $tsr_i = 1; $tsr_i <= 20; $tsr_i++ ) : ?>
									<tr>
										<td><?php echo (int) $tsr_i; ?></td>
										<?php foreach ( array( 5, 10, 15, 20 ) as $tsr_max ) : ?>
											<?php echo $tsr_i <= $tsr_max ? '<td><b>' . (int) ( $tsr_max + 1 - $tsr_i ) . '</b></td>' : '<td class="is-zero">-</td>'; ?>
										<?php endforeach; ?>
									</tr>
								<?php endfor; ?>
							</tbody>
						</table>
					</div>
				</details>
			</div>
		</section>

		<?php // ── Bonus races ── ?>
		<section class="tsr-pr-sec" id="bonus">
			<div class="tsr-pr-sec__l">
				<h2>Бонус състезания</h2>
				<p>Сезон 14 (2026)</p>
			</div>
			<div class="tsr-pr-sec__c">
				<p>
					В бонус състезание точките не зависят от категорията на дистанцията,
					а от мястото ѝ сред дистанциите на самото състезание: най-дългата
					носи най-много.
				</p>
				<ul class="tsr-pr-races">
					<?php foreach ( $tsr_pr_bonus as $tsr_b ) : ?>
						<li>
							<b><?php echo esc_html( $tsr_b[0] ); ?></b><small><?php echo esc_html( $tsr_b[1] ); ?></small>
							<div class="tsr-pr-pills">
								<?php foreach ( $tsr_b[2] as $tsr_km => $tsr_pts ) : ?>
									<span class="tsr-pr-pill"><?php echo esc_html( $tsr_km ); ?> <i><?php echo (int) $tsr_pts; ?> т.</i></span>
								<?php endforeach; ?>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
				<p class="tsr-pr-eg">
					Пример: победителят на 7 км в The Cactus Run получава 10 точки вместо
					5, а 20-ият на 26 км в 7 Hills Run получава 1 точка.
				</p>
			</div>
		</section>

		<?php // ── Season ranking ── ?>
		<section class="tsr-pr-sec" id="ranking">
			<div class="tsr-pr-sec__l">
				<h2>Годишен ранкинг</h2>
				<p>Как се подреждат бегачите в края на сезона.</p>
			</div>
			<div class="tsr-pr-sec__c">
				<ul class="tsr-pr-list">
					<li><b>Събират се всички стартове.</b> Няма задължителен брой: натрупват се точките от всички завършени стартове в сезона.</li>
					<li><b>Мъже и жени отделно.</b> Един ранкинг за мъже и един за жени, по едни и същи правила.</li>
					<li><b>Само финиш носи точки.</b> DNS, DNF, DSQ и OTL не носят точки и не влизат в класирането.</li>
					<li><b>При равни точки</b> предимство има участникът с повече подиуми (места от 1 до 3). При равен брой подиуми: с повече първи, после втори, после трети места.</li>
					<li><b>Категорията е на дистанцията, не на пола.</b> Всяка дистанция на дадено събитие се класифицира веднъж.</li>
					<li><b>Детските бягания и щафетите не носят точки</b> и не влизат в годишния ранкинг.</li>
					<li><b>Оранжеви номера за топ 10.</b> Първите десет мъже и първите десет жени в годишния ранкинг бягат през следващия сезон със специални оранжеви номера. Те показват, че през изминалия сезон бегачът се е класирал в топ 10.</li>
				</ul>
				<p><a class="tsr-pr-link" href="<?php echo esc_url( home_url( '/klasiraniya/' ) ); ?>">Виж годишния ранкинг ›</a></p>
			</div>
		</section>

		<?php // ── Participation rules ── ?>
		<section class="tsr-pr-sec" id="uchastie">
			<div class="tsr-pr-sec__l">
				<h2>Правила за участие</h2>
				<p>Важат за всяко състезание от сериите.</p>
			</div>
			<div class="tsr-pr-sec__c">
				<p>
					Всеки участник в Trail Series се задължава да спазва маркировката и да
					следва обозначеното трасе.
				</p>
				<div class="tsr-pr-accs">
					<?php $tsr_n = 0; ?>
					<?php foreach ( $tsr_pr_rules as $tsr_title => $tsr_items ) : ?>
						<details class="tsr-pr-acc"<?php echo 0 === $tsr_n++ ? ' open' : ''; ?>>
							<summary>
								<span class="tsr-pr-acc__t"><?php echo esc_html( $tsr_title ); ?></span>
								<span class="tsr-pr-acc__n"><?php echo esc_html( count( $tsr_items ) . ( 1 === count( $tsr_items ) ? ' правило' : ' правила' ) ); ?></span>
							</summary>
							<ul>
								<?php foreach ( $tsr_items as $tsr_item ) : ?>
									<li><?php echo esc_html( $tsr_item ); ?></li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php endforeach; ?>
				</div>
				<div class="tsr-pr-contact">
					<b>Имаш оплакване или въпрос?</b>
					Официално оплакване към провеждането на състезанието можеш да изпратиш на
					<a href="mailto:info@trailseries.bg">info@trailseries.bg</a>.
				</div>
			</div>
		</section>

	</div><!-- .tsr-container -->
</main>
<script>
( function () {
	// Points calculator (progressive enhancement: hidden without JS).
	var box = document.querySelector( '[data-tsr-pr-calc]' );
	if ( ! box ) { return; }
	var max = box.querySelector( 'select' ), place = box.querySelector( 'input' ), out = box.querySelector( '.tsr-pr-calc__out span' );
	function update() {
		var m = parseInt( max.value, 10 ), p = parseInt( place.value, 10 );
		out.textContent = ( p >= 1 && p <= m ) ? ( m + 1 - p ) : 0;
	}
	max.addEventListener( 'change', update );
	place.addEventListener( 'input', update );
	box.hidden = false;
	update();
}() );
</script>

<?php get_footer(); ?>
