import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import { appList, activeApp } from "../catalog.ts";
import { visibleNavigation } from "../../dashboard/constants/navigation.ts";

function load(file, dependencies) {
  const exports = {};
  const code = ts.transpileModule(readFileSync(new URL(file, import.meta.url), "utf8"), {
    compilerOptions: { module:ts.ModuleKind.CommonJS, target:ts.ScriptTarget.ES2022, jsx:ts.JsxEmit.ReactJSX },
  }).outputText;
  vm.runInNewContext(code, {exports, AbortController, Error, require(name) {
    if (!(name in dependencies)) throw Error(name);
    return dependencies[name];
  }});
  return exports;
}
const jsx = (type, props) => ({type, props});
const baseUser = {id:1,name:"QA",roles:[],permissions:[],employee_id:null};
function home(user, key, overview) {
  const entries = [key].map(key=>({key,name:key,description:key}));
  const apps = appList(entries, visibleNavigation(user));
  const {AppHome} = load("../Launcher.tsx", {
    "react/jsx-runtime":{jsx,jsxs:jsx},
    react:{createContext:()=>({}),useContext:()=>apps},
    "next/link":{default:"Link",__esModule:true},
    "next/navigation":{usePathname:()=>"/apps/"+key,redirect:href=>{throw Error("redirect:"+href);}},
    "@/components/ui/Icon":{Icon:"Icon"},
    "@/features/auth/Session":{useSession:()=>user},
    "@/features/dashboard/constants/navigation":{visibleNavigation},
    "./catalog":{activeApp}, "./ModuleOverview":{ModuleOverview:"ModuleOverview"},
    "./overview-data":{supportsOverview:()=>overview},
  });
  return AppHome;
}

test("overview landing keeps operational apps and denied catalogs do not redirect",()=>{
  assert.equal(home({...baseUser,permissions:["inventory.view"]},"inventory",true)().type,"ModuleOverview");
  assert.equal(home(baseUser,"inventory",false)().type,"p");
});
test("non-overview bookmarks replace with the first permitted operational page",()=>{
  assert.throws(home({...baseUser,permissions:["grn.view"]},"inventory",false),/redirect:\/goods-receipts/);
  assert.throws(home({...baseUser,permissions:["documents.view"]},"documents",false),/redirect:\/receipts/);
  assert.throws(home({...baseUser,permissions:["reports.view"]},"reporting",false),/redirect:\/dashboard/);
});

function hook() {
  let stored = null, previous, cleanup;
  const pending=[];
  const {useApiData} = load("../../modules/hooks/useApiData.ts", {
    react:{useState:()=>[stored,value=>{stored=typeof value==="function"?value(stored):value;}],useEffect:(effect,deps)=>{
      if (!previous || deps.some((value,i)=>value!==previous[i])) { cleanup?.(); previous=deps; cleanup=effect(); }
    }},
    "@/lib/api":{api:(path,options)=>new Promise((resolve,reject)=>pending.push({path,options,resolve,reject})),apiList:()=>{throw Error("overview must use bounded API");}},
  });
  return {render:function useResult(path,revision=0) { return useApiData(path,revision); },pending};
}
const flush=()=>new Promise(resolve=>setImmediate(resolve));
test("pagination total uses server metadata instead of a five-row page", async()=>{
  const h=hook(); assert.equal(h.render("items?per_page=5").loading,true);
  h.pending[0].resolve({data:[{id:1}],meta:{pagination:{last_page:8,total:38}}}); await flush();
  assert.equal(h.render("items?per_page=5").paginationTotal,38);
});
test("zero is distinct from missing or invalid pagination totals",async()=>{
  for (const [total,expected] of [[0,0],[undefined,undefined],[-1,undefined],[1.5,undefined],["5",undefined]]) {
    const h=hook(); h.render("items?per_page=1");
    h.pending[0].resolve({data:[],meta:{pagination:{last_page:1,total}}}); await flush();
    assert.equal(h.render("items?per_page=1").paginationTotal,expected);
  }
});
test("changing PT cancels the old response and never reuses its total",async()=>{
  const h=hook(); h.render("items?company_id=1"); h.render("items?company_id=2");
  assert.equal(h.pending[0].options.signal.aborted,true);
  h.pending[0].resolve({data:[{id:1}],meta:{pagination:{total:99}}}); await flush();
  assert.equal(h.render("items?company_id=2").paginationTotal,undefined);
  h.pending[1].resolve({data:[],meta:{pagination:{total:0}}}); await flush();
  assert.equal(h.render("items?company_id=2").paginationTotal,0);
});
test("refresh hides stale total and forbidden remains an error",async()=>{
  const h=hook(); h.render("items"); h.pending[0].resolve({data:[],meta:{pagination:{total:5}}}); await flush();
  assert.equal(h.render("items",1).paginationTotal,undefined);
  h.pending[1].reject(Object.assign(Error("Forbidden"),{status:403})); await flush();
  const result=h.render("items",1); assert.equal(result.status,403); assert.equal(result.error,"Forbidden"); assert.equal(result.paginationTotal,undefined);
});
test("hook instances never share another account's results",async()=>{
  const a=hook(), b=hook(); a.render("items"); b.render("items");
  a.pending[0].resolve({data:[{id:1}],meta:{pagination:{total:8}}}); await flush();
  assert.equal(a.render("items").paginationTotal,8); assert.equal(b.render("items").data,null); assert.equal(b.render("items").loading,true);
});

const treeNodes = node => Array.isArray(node) ? node.flatMap(treeNodes) : node && typeof node === "object" ? [node,...treeNodes(node.props?.children)] : [];
test("sidebar keeps application links isolated and reopens the active route group",()=>{
  const user={...baseUser,permissions:["items.view","inventory.view","po.view","po.create"]};
  const app=appList([{key:"inventory",name:"Inventory",description:"Stock"}],visibleNavigation(user))[0];
  const group={open:false};
  const effects=[];
  const {Sidebar}=load("../../../components/layouts/Sidebar.tsx",{
    "react/jsx-runtime":{jsx,jsxs:jsx},
    react:{useEffect:effect=>effects.push(effect),useRef:()=>({current:{querySelector:selector=>selector==='[aria-current="page"]'?{closest:()=>group}:null}}),useSyncExternalStore:()=>false},
    "next/link":{default:"Link",__esModule:true},"next/navigation":{usePathname:()=>"/items"},
    "@/components/ui/Icon":{Icon:"Icon"},"@/features/auth/Session":{useSession:()=>user},
    "@/features/dashboard/constants/navigation":{visibleNavigation},
    "@/features/workspace/overview-data":{supportsOverview:()=>true},"./Brand":{Brand:"Brand"},
  });
  const all=treeNodes(Sidebar({open:false,close(){},app,collapsed:false,toggle(){}}));
  const links=all.filter(node=>node.type==="Link");
  assert.ok(links.some(node=>node.props.href==="/apps/inventory"));
  assert.ok(!links.some(node=>node.props.href==="/purchase-orders"));
  assert.equal(links.find(node=>node.props.href==="/items").props["aria-current"],"page");
  effects.forEach(effect=>effect()); assert.equal(group.open,true);
});
