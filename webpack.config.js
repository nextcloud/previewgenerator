const path = require('path')
const webpackConfig = require('@nextcloud/webpack-vue-config')

webpackConfig.entry = {
	adminSettings: path.join(__dirname, 'src', 'adminSettings.js'),
}

// The app may live in custom_apps/ (writable install path, not apps/).
// 'auto' lets webpack work out the public path from the loaded script URL,
// so lazy chunks load correctly from either location.
webpackConfig.output.publicPath = 'auto'

webpackConfig.module.rules.push({
	test: /\.m?js$/,
	resolve: {
		fullySpecified: false,
	},
})

module.exports = webpackConfig
