<?php
/**
 * Prints the packing slips as one standalone HTML page.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * A page of slips for the browser to print or save as PDF: the browser shapes Arabic and handles right-to-left,
 * so the plugin needs no PDF library and no font. No script, no outside request. Every value is escaped here.
 */
final class Slip_Renderer {

	/** System fonts only; the first ones carry Arabic. */
	const FONTS = '"Segoe UI", Tahoma, "Noto Naskh Arabic", "Noto Sans Arabic", Arial, "Helvetica Neue", sans-serif';

	/**
	 * Echo the whole page.
	 *
	 * @param array[] $slips Slip::build() results.
	 * @param string  $lang  ar|fr|en.
	 * @param string  $logo  Logo URL of the site ('' for none).
	 */
	public static function page( array $slips, $lang, $logo = '' ) {
		$lang = Slip_Strings::language( $lang );
		$text = Slip_Strings::get( $lang );
		$dir  = Slip_Strings::direction( $lang );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( $lang ); ?>" dir="<?php echo esc_attr( $dir ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?php echo esc_html( $text['title'] ); ?></title>
<style>
		<?php echo self::css(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static stylesheet, no variable data. ?>
</style>
</head>
<body>
<div class="bar"><button type="button" onclick="window.print()"><?php echo esc_html( $text['print'] ); ?></button></div>
		<?php
		foreach ( $slips as $slip ) {
			self::slip( $slip, $text, $logo );
		}
		?>
</body>
</html>
		<?php
	}

	/**
	 * Echo one slip.
	 *
	 * @param array  $s    Slip::build() result.
	 * @param array  $text Slip texts.
	 * @param string $logo Logo URL.
	 */
	public static function slip( array $s, array $text, $logo = '' ) {
		$none = $text['none'];
		?>
<section class="slip">
	<header>
		<?php if ( '' !== $logo ) : ?>
			<img class="logo" src="<?php echo esc_url( $logo ); ?>" alt="">
		<?php endif; ?>
		<div class="store"><bdi><?php echo esc_html( $s['store'] ); ?></bdi></div>
		<div class="meta">
			<?php echo esc_html( $text['order'] ); ?> <strong dir="ltr"><?php echo esc_html( $s['number'] ); ?></strong>
			<?php if ( '' !== $s['date'] ) : ?>
				· <?php echo esc_html( $text['date'] ); ?> <span dir="ltr"><?php echo esc_html( $s['date'] ); ?></span>
			<?php endif; ?>
		</div>
	</header>

	<div class="row"><span class="label"><?php echo esc_html( $text['customer'] ); ?></span><span class="value big"><bdi><?php echo esc_html( '' !== $s['name'] ? $s['name'] : $none ); ?></bdi></span></div>
	<div class="row">
		<span class="label"><?php echo esc_html( $text['phone'] ); ?></span>
		<span class="value">
			<span class="phone" dir="ltr"><?php echo esc_html( '' !== $s['phone'] ? $s['phone'] : $none ); ?></span>
			<?php if ( '' !== $s['phone_intl'] ) : ?>
				<span class="intl"><?php echo esc_html( $text['phone_std'] ); ?>: <span dir="ltr"><?php echo esc_html( $s['phone_intl'] ); ?></span></span>
			<?php endif; ?>
		</span>
	</div>
	<div class="row">
		<span class="label"><?php echo esc_html( $text['address'] ); ?></span>
		<span class="value">
			<?php if ( $s['address'] ) : ?>
				<?php foreach ( $s['address'] as $line ) : ?>
					<span class="line"><bdi><?php echo esc_html( $line ); ?></bdi></span>
				<?php endforeach; ?>
			<?php else : ?>
				<?php echo esc_html( $none ); ?>
			<?php endif; ?>
		</span>
	</div>
	<div class="row"><span class="label"><?php echo esc_html( $text['city'] ); ?></span><span class="value big"><bdi><?php echo esc_html( '' !== $s['city'] ? $s['city'] : $none ); ?></bdi></span></div>

	<div class="row">
		<span class="label"><?php echo esc_html( $text['items'] ); ?></span>
		<span class="value">
			<?php foreach ( $s['items'] as $item ) : ?>
				<span class="item">
					<span class="item-name"><bdi><?php echo esc_html( $item['name'] ); ?></bdi></span>
					<span class="qty"><span class="qty-label"><?php echo esc_html( $text['qty'] ); ?></span> <strong class="qty-num" dir="ltr"><?php echo esc_html( $item['qty'] ); ?></strong></span>
				</span>
			<?php endforeach; ?>
		</span>
	</div>
		<?php if ( '' !== $s['note'] ) : ?>
		<div class="row"><span class="label"><?php echo esc_html( $text['note'] ); ?></span><span class="value note"><bdi><?php echo esc_html( $s['note'] ); ?></bdi></span></div>
	<?php endif; ?>
		<?php if ( '' !== $s['shipping'] ) : ?>
		<div class="row"><span class="label"><?php echo esc_html( $text['shipping'] ); ?></span><span class="value"><bdi><?php echo esc_html( $s['shipping'] ); ?></bdi></span></div>
	<?php endif; ?>
	<div class="row"><span class="label"><?php echo esc_html( $text['whatsapp'] ); ?></span><span class="value"><?php echo esc_html( $s['whatsapp'] ); ?></span></div>

		<?php if ( $s['is_cod'] ) : ?>
		<div class="cash cod">
			<div class="cash-label"><?php echo esc_html( $text['collect'] ); ?></div>
			<div class="cash-amount" dir="ltr"><?php echo esc_html( $s['amount'] . ' ' . $s['currency'] ); ?></div>
		</div>
	<?php else : ?>
		<div class="cash paid">
			<div class="cash-amount"><?php echo esc_html( $text['paid'] ); ?></div>
		</div>
	<?php endif; ?>
</section>
		<?php
	}

	/**
	 * The page stylesheet: screen preview, print, A5 and A4.
	 *
	 * @return string
	 */
	private static function css() {
		return implode(
			"\n",
			array(
				'* { box-sizing: border-box; }',
				'html, body { margin: 0; padding: 0; background: #f0f0f1; color: #000; font-family: ' . self::FONTS . '; font-size: 12pt; line-height: 1.45; }',
				'.bar { padding: 10px; text-align: center; }',
				'.bar button { font: inherit; padding: 6px 18px; cursor: pointer; }',
				'.slip { width: 148mm; max-width: 100%; margin: 10px auto; padding: 8mm; background: #fff; border: 1px solid #c3c4c7; break-inside: avoid; page-break-inside: avoid; }',
				'.slip header { border-bottom: 2px solid #000; padding-bottom: 4px; margin-bottom: 6px; }',
				'.logo { max-height: 14mm; max-width: 50mm; display: block; margin-bottom: 4px; }',
				'.store { font-size: 14pt; font-weight: 700; overflow-wrap: anywhere; }',
				'.meta { font-size: 11pt; }',
				'.row { display: flex; gap: 8px; padding: 4px 0; border-bottom: 1px solid #ccc; }',
				'.label { flex: 0 0 28%; font-size: 10pt; color: #333; }',
				'.value { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; word-break: break-word; }',
				'.value.big { font-size: 14pt; font-weight: 700; }',
				'.line { display: block; }',
				'.item { display: block; padding: 3px 0; border-bottom: 1px dotted #999; break-inside: avoid; page-break-inside: avoid; }',
				'.item:last-child { border-bottom: 0; }',
				'.item-name { display: block; }',
				'.qty { display: inline-block; margin-top: 2px; padding: 1px 10px; border: 2px solid #000; font-weight: 700; font-size: 13pt; }',
				'.qty-num { font-size: 15pt; unicode-bidi: isolate; }',
				'.phone { display: inline-block; font-size: 18pt; font-weight: 700; letter-spacing: .5px; unicode-bidi: isolate; }',
				'.intl { display: block; font-size: 10pt; color: #333; }',
				'.note { font-style: italic; }',
				'.cash { margin-top: 8px; padding: 8px; text-align: center; border: 3px solid #000; }',
				'.cash.paid { border-style: dashed; }',
				'.cash-label { font-size: 11pt; font-weight: 700; }',
				'.cash-amount { font-size: 26pt; font-weight: 800; line-height: 1.2; overflow-wrap: anywhere; }',
				'.cash.paid .cash-amount { font-size: 18pt; }',
				'@page { margin: 6mm; }',
				'@media print {',
				'	html, body { background: #fff; }',
				'	.bar { display: none; }',
				'	.slip { width: 100%; max-width: none; margin: 0; padding: 0; border: 0; page-break-after: always; break-after: page; }',
				'	.slip:last-of-type { page-break-after: auto; break-after: auto; }',
				'}',
			)
		);
	}
}
