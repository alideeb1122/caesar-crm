require('esbuild').buildSync({entryPoints:['main.js'],bundle:true,minify:true,outfile:'view.js',define:{'process.env.NODE_ENV':'"production"'},loader:{'.woff2':'dataurl','.ttf':'dataurl'}})
