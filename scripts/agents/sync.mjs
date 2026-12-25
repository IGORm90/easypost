import { fileURLToPath } from 'node:url'
import { writeOutputs } from './generate.mjs'

const root = fileURLToPath(new URL('../../', import.meta.url))

for (const path of writeOutputs(root)) {
    console.log(`wrote ${path}`)
}
