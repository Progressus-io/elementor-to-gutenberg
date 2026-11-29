import { RichText } from '@wordpress/block-editor';
import metadata from './block.json';

/**
 * Version 1 of the Icon Box save output.
 *
 * It built the icon as a string of HTML and handed it to
 * dangerouslySetInnerHTML, interpolating attribute values straight into
 * attribute positions. The current save() builds the same nodes as React
 * elements instead, which serialises slightly differently, so this deprecation
 * keeps every Icon Box already in a post validating - and migrates it silently
 * the next time that post is saved.
 *
 * Do not "tidy" this function: it has to reproduce the old markup exactly.
 *
 * @param {Object} props            Block props.
 * @param {Object} props.attributes Block attributes.
 *
 * @return {Element} The v1 markup.
 */
const v1Save = ( { attributes } ) => {
	const {
		icon,
		iconStyle,
		svgUrl,
		svgStyle,
		size,
		title,
		description,
		titleSize,
		titleColor,
		descriptionSize,
		descriptionColor,
		alignment,
		className,
		anchor,
	} = attributes;

	const wrapperClasses = arrayUnique( [
		'wp-block-icon-box',
		className,
	] ).join( ' ' );

	const iconHtml = svgUrl
		? `<img src="${ svgUrl }" alt="" style="${
				svgStyle ? svgStyle : `width:${ size }px;height:auto;`
		  }" class="svg-icon" />`
		: `<i class="${ iconStyle } ${ icon }" style="font-size:${ size }px;"></i>`;

	return (
		<div
			className={ wrapperClasses }
			style={ { textAlign: alignment } }
			id={ anchor || undefined }
		>
			<div
				className="icon-box-icon"
				dangerouslySetInnerHTML={ { __html: iconHtml } }
			/>
			{ title && (
				<RichText.Content
					tagName="h3"
					className="icon-box-title"
					value={ title }
					style={ {
						fontSize: `${ titleSize }px`,
						color: titleColor,
					} }
				/>
			) }
			{ description && (
				<RichText.Content
					tagName="div"
					className="icon-box-description"
					value={ description }
					style={ {
						fontSize: `${ descriptionSize }px`,
						color: descriptionColor,
					} }
				/>
			) }
		</div>
	);
};

function arrayUnique( arr ) {
	return Array.from( new Set( ( arr || [] ).filter( Boolean ) ) );
}

const v2ParseStyleString = ( str ) => {
	return String( str )
		.split( ';' )
		.reduce( ( acc, rule ) => {
			const parts = rule.split( ':' );
			const prop = parts[ 0 ] ? parts[ 0 ].trim() : '';
			const val = parts[ 1 ] ? parts.slice( 1 ).join( ':' ).trim() : '';
			if ( ! prop || ! val ) {
				return acc;
			}
			const jsProp = prop.replace( /-([a-z])/g, function ( _, c ) {
				return c.toUpperCase();
			} );
			acc[ jsProp ] = val;
			return acc;
		}, {} );
};

const v2TextStyle = ( size, color ) => {
	const style = { fontSize: `${ size }px` };

	if ( color ) {
		style.color = color;
	}

	return style;
};

/**
 * Version 2 of the Icon Box save output.
 *
 * It always wrote a font size on the title and the description, even a size of
 * 0. The current save() leaves a size of 0 out, so this keeps an icon box that
 * was saved with `font-size:0px` validating.
 *
 * Do not "tidy" this function: it has to reproduce the old markup exactly.
 *
 * @param {Object} props            Block props.
 * @param {Object} props.attributes Block attributes.
 *
 * @return {Element} The v2 markup.
 */
const v2Save = ( { attributes } ) => {
	const {
		icon,
		iconStyle,
		svgUrl,
		svgStyle,
		size,
		title,
		description,
		titleTag,
		titleSize,
		titleColor,
		descriptionSize,
		descriptionColor,
		alignment,
		className,
		anchor,
	} = attributes;

	const wrapperClasses = arrayUnique( [
		'wp-block-icon-box',
		className,
	] ).join( ' ' );

	let iconElement = null;

	if ( svgUrl ) {
		iconElement = (
			<img
				src={ svgUrl }
				alt=""
				style={
					svgStyle
						? v2ParseStyleString( svgStyle )
						: { width: `${ size }px`, height: 'auto' }
				}
				className="svg-icon"
			/>
		);
	} else if ( icon ) {
		iconElement = (
			<i
				className={ `${ iconStyle } ${ icon }` }
				style={ { fontSize: `${ size }px` } }
			/>
		);
	}

	return (
		<div
			className={ wrapperClasses }
			style={ { textAlign: alignment } }
			id={ anchor || undefined }
		>
			{ iconElement && (
				<div className="icon-box-icon">{ iconElement }</div>
			) }
			{ title && (
				<RichText.Content
					tagName={ titleTag }
					className="icon-box-title"
					value={ title }
					style={ v2TextStyle( titleSize, titleColor ) }
				/>
			) }
			{ description && (
				<RichText.Content
					tagName="div"
					className="icon-box-description"
					value={ description }
					style={ v2TextStyle( descriptionSize, descriptionColor ) }
				/>
			) }
		</div>
	);
};

export default [
	{
		apiVersion: metadata.apiVersion,
		attributes: metadata.attributes,
		supports: metadata.supports,
		save: v2Save,
	},
	{
		apiVersion: metadata.apiVersion,
		attributes: metadata.attributes,
		supports: metadata.supports,
		save: v1Save,
	},
];
