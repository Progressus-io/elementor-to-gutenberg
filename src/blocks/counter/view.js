/* global requestAnimationFrame, IntersectionObserver */
document.addEventListener( 'DOMContentLoaded', function () {
	const counters = document.querySelectorAll(
		'.wp-block-blockshift-counter'
	);

	const startCounter = ( counter ) => {
		const countValue = counter.querySelector( '.counter-value' );
		// Saved blocks keep the values on .counter-preview; the wrapper only held them in the old server-rendered markup.
		const source = counter.querySelector( '.counter-preview' ) || counter;
		const startVal = parseInt( source.dataset.start || 0 );
		const endVal = parseInt( source.dataset.end || 100 );
		const duration = parseInt( source.dataset.duration || 2000 );

		let startTime = null;

		const animation = ( currentTime ) => {
			if ( ! startTime ) {
				startTime = currentTime;
			}
			const timeElapsed = currentTime - startTime;
			const progress = Math.min( timeElapsed / duration, 1 );

			const currentCount = Math.floor(
				startVal + ( endVal - startVal ) * progress
			);
			countValue.textContent = currentCount;

			if ( progress < 1 ) {
				requestAnimationFrame( animation );
			}
		};

		requestAnimationFrame( animation );
	};

	// Start counter when element is in viewport
	const observer = new IntersectionObserver( ( entries ) => {
		entries.forEach( ( entry ) => {
			if ( entry.isIntersecting ) {
				startCounter( entry.target );
				observer.unobserve( entry.target );
			}
		} );
	} );

	counters.forEach( ( counter ) => observer.observe( counter ) );
} );
