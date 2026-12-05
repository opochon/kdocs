import { readFileSync } from 'node:fs';
const code = readFileSync(process.argv[2], 'utf8');
class DCLogic { constructor() { this.state = {}; } setState(s) { Object.assign(this.state, s); } }
const Component = new Function('DCLogic', code + '\nreturn Component;')(DCLogic);
const valeurs = new Component({}).renderVals();
console.log(JSON.stringify(Object.fromEntries(Object.entries(valeurs).map(([k, v]) => [k,
  Array.isArray(v) && v.length && typeof v[0] === 'object' ? Object.keys(v[0]) : null]))));
