export type AccessScope = { all: boolean; area_ids: string[]; pop_ids: string[]; nas_ids: string[]; assignee_ids: string[] };
export const unrestrictedScope = (): AccessScope => ({all:true,area_ids:[],pop_ids:[],nas_ids:[],assignee_ids:[]});
export const copyScope = (scope: AccessScope): AccessScope => ({all:scope.all,area_ids:[...scope.area_ids],pop_ids:[...scope.pop_ids],nas_ids:[...scope.nas_ids],assignee_ids:[...scope.assignee_ids]});
